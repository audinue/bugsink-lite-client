import json
import linecache
import os
import platform
import socket
import sys
import sysconfig
import threading
import time
import traceback
import urllib.parse
import urllib.request
import uuid

SDK = {"name": "bugsink-lite-client.python", "version": "0.1.0"}
MAX_PENDING = 30
MAX_CAUSES = 5
MAX_FRAMES = 60
MAX_STRING = 8192
CONTEXT_LINES = 5
LEVELS = {"fatal", "error", "warning", "info", "debug"}
STDLIB = tuple({os.path.realpath(sysconfig.get_paths()[name]) for name in ("stdlib", "platstdlib")})

_options = {}
_target = None
_pending = set()
_lock = threading.Lock()
_hooks_installed = False


def init(dsn=None, environment=None, release=None, server_name=None, tags=None, timeout=5.0, capture_uncaught=True, **_ignored):
    global _options, _target, _hooks_installed
    dsn = dsn or os.environ.get("SENTRY_DSN")
    _options = {
        "environment": environment or os.environ.get("SENTRY_ENVIRONMENT") or "production",
        "release": release or os.environ.get("SENTRY_RELEASE"),
        "server_name": server_name or socket.gethostname(),
        "tags": dict(tags or {}),
        "timeout": timeout,
    }
    _target = None
    if not dsn:
        return
    parsed = urllib.parse.urlsplit(dsn)
    segments = [part for part in parsed.path.split("/") if part]
    if not parsed.username or not segments or not parsed.hostname:
        print("[bugsink] invalid DSN", file=sys.stderr)
        return
    project_id = segments.pop()
    base = "/" + "/".join(segments) if segments else ""
    host = parsed.hostname + (f":{parsed.port}" if parsed.port else "")
    _target = {"dsn": dsn, "key": parsed.username, "endpoint": f"{parsed.scheme}://{host}{base}/api/{project_id}/envelope/"}
    if capture_uncaught and not _hooks_installed:
        _hooks_installed = True
        _install_hooks()


def _install_hooks():
    previous_excepthook = sys.excepthook
    previous_thread_hook = threading.excepthook

    def excepthook(kind, value, trace):
        if not issubclass(kind, KeyboardInterrupt):
            capture_exception(value, level="fatal", mechanism={"type": "excepthook", "handled": False})
            flush(2.0)
        previous_excepthook(kind, value, trace)

    def thread_hook(args):
        if args.exc_value is not None and not issubclass(args.exc_type, SystemExit):
            capture_exception(args.exc_value, mechanism={"type": "threading", "handled": False})
        previous_thread_hook(args)

    sys.excepthook = excepthook
    threading.excepthook = thread_hook


def _clip(value):
    value = str(value)
    return value[:MAX_STRING] + "…" if len(value) > MAX_STRING else value


def _frames(trace):
    frames = []
    for summary, lineno in list(traceback.walk_tb(trace))[-MAX_FRAMES:]:
        code = summary.f_code
        filename = code.co_filename
        in_app = not ("site-packages" in filename or "dist-packages" in filename or filename.startswith("<") or os.path.realpath(filename).startswith(STDLIB))
        frame = {
            "filename": filename,
            "abs_path": filename,
            "function": code.co_name,
            "module": summary.f_globals.get("__name__"),
            "lineno": lineno,
            "in_app": in_app,
        }
        if in_app:
            lines = linecache.getlines(filename)
            index = lineno - 1
            if 0 <= index < len(lines):
                cut = lambda text: text.rstrip("\r\n")[:300]
                frame["context_line"] = cut(lines[index])
                frame["pre_context"] = [cut(line) for line in lines[max(0, index - CONTEXT_LINES):index]]
                frame["post_context"] = [cut(line) for line in lines[index + 1:index + 1 + CONTEXT_LINES]]
        frames.append(frame)
    return {"frames": frames} if frames else None


def _exception_values(error, mechanism):
    values = []
    seen = set()
    current = error
    while current is not None and len(values) < MAX_CAUSES and id(current) not in seen:
        seen.add(id(current))
        kind = type(current)
        values.insert(0, {
            "type": kind.__name__,
            "module": kind.__module__,
            "value": _clip(current),
            "stacktrace": _frames(current.__traceback__),
            "mechanism": mechanism if not values else {"type": "chained", "handled": True},
        })
        current = current.__cause__ or (None if current.__suppress_context__ else current.__context__)
    return values


def _normalize(value, depth=0):
    if value is None or isinstance(value, (bool, int, float)):
        return value
    if isinstance(value, str):
        return _clip(value)
    if depth >= 4:
        return "[Object]"
    if isinstance(value, dict):
        return {str(key): _normalize(item, depth + 1) for key, item in list(value.items())[:50]}
    if isinstance(value, (list, tuple, set)):
        return [_normalize(item, depth + 1) for item in list(value)[:50]]
    return _clip(repr(value))


def _event(level, fields, context):
    tags = {key: str(value)[:200] for key, value in {**_options["tags"], **(context.get("tags") or {})}.items() if value is not None}
    event = {
        "event_id": uuid.uuid4().hex,
        "timestamp": time.time(),
        "platform": "python",
        "level": context.get("level") if context.get("level") in LEVELS else level,
        "environment": _options["environment"],
        "release": _options["release"],
        "server_name": _options["server_name"],
        "tags": tags,
        "contexts": {
            "runtime": {"name": "CPython", "version": platform.python_version()},
            "os": {"name": platform.system()},
        },
        "sdk": SDK,
    }
    if context.get("extra"):
        event["extra"] = _normalize(context["extra"])
    user = context.get("user")
    if user and any(user.values()):
        event["user"] = _normalize(user)
    if context.get("fingerprint"):
        event["fingerprint"] = list(context["fingerprint"])
    event.update(fields)
    return event


def _post(event):
    try:
        body = "\n".join([
            json.dumps({"event_id": event["event_id"], "dsn": _target["dsn"], "sent_at": time.strftime("%Y-%m-%dT%H:%M:%SZ", time.gmtime()), "sdk": SDK}),
            '{"type":"event"}',
            json.dumps(event, default=repr),
        ]).encode()
        request = urllib.request.Request(_target["endpoint"], data=body, method="POST", headers={
            "Content-Type": "application/x-sentry-envelope",
            "X-Sentry-Auth": f"Sentry sentry_version=7, sentry_key={_target['key']}, sentry_client={SDK['name']}/{SDK['version']}",
        })
        with urllib.request.urlopen(request, timeout=_options["timeout"]) as response:
            response.read(4096)
    except Exception as error:
        print(f"[bugsink] send failed {error!r}"[:300], file=sys.stderr)


def _send(event):
    def run():
        try:
            _post(event)
        finally:
            with _lock:
                _pending.discard(thread)

    thread = threading.Thread(target=run, name="bugsink-send", daemon=True)
    with _lock:
        if _target is None or len(_pending) >= MAX_PENDING:
            return
        _pending.add(thread)
    thread.start()


def capture_exception(error=None, level=None, tags=None, extra=None, user=None, fingerprint=None, mechanism=None):
    if _target is None:
        return None
    if error is None:
        error = sys.exc_info()[1]
    if error is None:
        return None
    context = {"level": level, "tags": tags, "extra": extra, "user": user, "fingerprint": fingerprint}
    values = _exception_values(error, mechanism or {"type": "generic", "handled": True})
    event = _event("error", {"exception": {"values": values}}, context)
    _send(event)
    return event["event_id"]


def capture_message(message, level=None, tags=None, extra=None, user=None, fingerprint=None):
    if _target is None:
        return None
    context = {"level": level, "tags": tags, "extra": extra, "user": user, "fingerprint": fingerprint}
    event = _event("info", {"message": {"formatted": _clip(message)}}, context)
    _send(event)
    return event["event_id"]


def flush(timeout=2.0):
    deadline = time.monotonic() + timeout
    with _lock:
        threads = list(_pending)
    for thread in threads:
        thread.join(max(0.0, deadline - time.monotonic()))
    with _lock:
        return not _pending
