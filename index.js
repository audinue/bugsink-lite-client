import { readFileSync, statSync } from "node:fs";
import { hostname } from "node:os";
import { fileURLToPath } from "node:url";

const SDK = { name: "bugsink-lite-client.js", version: "0.1.0" };
const MAX_PENDING = 30;
const MAX_CAUSES = 5;
const MAX_FRAMES = 60;
const MAX_STRING = 8192;
const MAX_SOURCE_BYTES = 512 * 1024;
const MAX_SOURCE_FILES = 30;
const CONTEXT_LINES = 5;
const LEVELS = new Set(["fatal", "error", "warning", "info", "debug"]);

let options = null;
let target = null;
const pending = new Set();
const sources = new Map();
let handlersInstalled = false;

function parseDsn(dsn) {
  const url = new URL(dsn);
  const projectId = url.pathname.split("/").filter(Boolean).pop();
  if (!url.username || !projectId) throw new Error("Invalid DSN");
  const base = url.pathname.replace(/\/[^/]*\/?$/, "");
  return {
    dsn,
    key: url.username,
    endpoint: `${url.protocol}//${url.host}${base}/api/${projectId}/envelope/`,
  };
}

export function init(config = {}) {
  options = {
    environment: process.env.SENTRY_ENVIRONMENT || "production",
    release: process.env.SENTRY_RELEASE || undefined,
    serverName: hostname(),
    timeout: 5000,
    captureUncaught: true,
    ...config,
  };
  target = null;
  if (!options.dsn) return;
  try {
    target = parseDsn(options.dsn);
  } catch (error) {
    console.error("[bugsink] invalid DSN", error.message);
    return;
  }
  if (options.captureUncaught && !handlersInstalled) {
    handlersInstalled = true;
    process.on("uncaughtException", (error) => {
      console.error(error);
      captureException(error, { level: "fatal", mechanism: { type: "onuncaughtexception", handled: false } });
      flush(2000).finally(() => process.exit(1));
    });
    process.on("unhandledRejection", (reason) => {
      console.error(reason);
      captureException(reason, { mechanism: { type: "onunhandledrejection", handled: false } });
    });
  }
}

function clip(value) {
  return typeof value === "string" && value.length > MAX_STRING ? value.slice(0, MAX_STRING) + "…" : value;
}

function sourceLines(file) {
  if (sources.has(file)) return sources.get(file);
  let lines = null;
  try {
    const path = file.startsWith("file://") ? fileURLToPath(file) : file;
    if (path.startsWith("/") && statSync(path).size <= MAX_SOURCE_BYTES) lines = readFileSync(path, "utf8").split("\n");
  } catch {}
  if (sources.size >= MAX_SOURCE_FILES) sources.delete(sources.keys().next().value);
  sources.set(file, lines);
  return lines;
}

function parseFrame(line) {
  const match =
    line.match(/^\s*at (?:async )?(.+?) \((.+?):(\d+):(\d+)\)$/) ??
    line.match(/^\s*at (?:async )?()(.+?):(\d+):(\d+)$/);
  if (!match) return null;
  const [, fn, file, lineno, colno] = match;
  const frame = {
    function: fn || "?",
    filename: file,
    abs_path: file,
    lineno: Number(lineno),
    colno: Number(colno),
    in_app: !/node_modules|^node:|^native|^internal[:/]|^bun:/.test(file),
  };
  if (frame.in_app) {
    const lines = sourceLines(file);
    const index = frame.lineno - 1;
    if (lines && index >= 0 && index < lines.length) {
      const cut = (text) => (text.length > 300 ? text.slice(0, 300) : text);
      frame.context_line = cut(lines[index]);
      frame.pre_context = lines.slice(Math.max(0, index - CONTEXT_LINES), index).map(cut);
      frame.post_context = lines.slice(index + 1, index + 1 + CONTEXT_LINES).map(cut);
    }
  }
  return frame;
}

function stacktrace(stack) {
  if (typeof stack !== "string") return undefined;
  const frames = stack.split("\n").map(parseFrame).filter(Boolean).slice(0, MAX_FRAMES).reverse();
  return frames.length ? { frames } : undefined;
}

function exceptionValues(error, mechanism) {
  const values = [];
  let current = error;
  const seen = new Set();
  while (current && values.length < MAX_CAUSES && !seen.has(current)) {
    seen.add(current);
    const isError = current instanceof Error || (typeof current === "object" && "message" in current && "stack" in current);
    values.unshift({
      type: isError ? current.name || current.constructor?.name || "Error" : "Error",
      value: clip(isError ? String(current.message) : typeof current === "string" ? current : safeJson(current)),
      stacktrace: isError ? stacktrace(current.stack) : undefined,
      mechanism: values.length === 0 ? mechanism : { type: "chained", handled: true },
    });
    current = isError ? current.cause : null;
  }
  return values;
}

function safeJson(value) {
  try {
    return JSON.stringify(value) ?? String(value);
  } catch {
    return String(value);
  }
}

function normalize(value, depth = 0) {
  if (value === null || value === undefined || typeof value === "boolean" || typeof value === "number") return value;
  if (typeof value === "string") return clip(value);
  if (typeof value === "bigint" || typeof value === "symbol" || typeof value === "function") return String(value);
  if (value instanceof Error) return { name: value.name, message: clip(value.message) };
  if (value instanceof Date) return value.toISOString();
  if (depth >= 4) return "[Object]";
  if (Array.isArray(value)) return value.slice(0, 50).map((item) => normalize(item, depth + 1));
  const out = {};
  for (const [key, item] of Object.entries(value).slice(0, 50)) out[key] = normalize(item, depth + 1);
  return out;
}

function hint(value) {
  if (typeof value === "string") return { level: value };
  return value && typeof value === "object" ? value : {};
}

function buildEvent(fields, context) {
  const level = LEVELS.has(context.level) ? context.level : fields.level;
  const tags = {};
  for (const [key, value] of Object.entries({ ...options.tags, ...context.tags })) {
    if (value !== undefined && value !== null) tags[key] = String(value).slice(0, 200);
  }
  const user = context.user && Object.values(context.user).some((value) => value) ? normalize(context.user) : undefined;
  return {
    ...fields,
    event_id: crypto.randomUUID().replace(/-/g, ""),
    timestamp: Date.now() / 1000,
    platform: "node",
    level,
    environment: options.environment,
    release: options.release,
    server_name: options.serverName,
    tags,
    extra: context.extra ? normalize(context.extra) : undefined,
    user,
    fingerprint: context.fingerprint,
    contexts: {
      runtime: process.versions.bun ? { name: "bun", version: process.versions.bun } : { name: "node", version: process.versions.node },
      os: { name: process.platform },
    },
    sdk: SDK,
  };
}

function send(event) {
  if (!target || pending.size >= MAX_PENDING) return;
  const body = [
    JSON.stringify({ event_id: event.event_id, dsn: target.dsn, sent_at: new Date().toISOString(), sdk: SDK }),
    JSON.stringify({ type: "event" }),
    JSON.stringify(event),
  ].join("\n");
  const request = fetch(target.endpoint, {
    method: "POST",
    headers: {
      "content-type": "application/x-sentry-envelope",
      "x-sentry-auth": `Sentry sentry_version=7, sentry_key=${target.key}, sentry_client=${SDK.name}/${SDK.version}`,
    },
    body,
    signal: AbortSignal.timeout(options.timeout),
  })
    .then(async (response) => {
      if (!response.ok) console.error(`[bugsink] send failed ${response.status} ${(await response.text()).slice(0, 200)}`);
    })
    .catch((error) => console.error("[bugsink] send failed", error.message))
    .finally(() => pending.delete(request));
  pending.add(request);
}

export function captureException(error, context) {
  if (!target) return undefined;
  const ctx = hint(context);
  const event = buildEvent(
    { level: "error", exception: { values: exceptionValues(error, ctx.mechanism ?? { type: "generic", handled: true }) } },
    ctx,
  );
  send(event);
  return event.event_id;
}

export function captureMessage(message, context) {
  if (!target) return undefined;
  const ctx = hint(context);
  const event = buildEvent({ level: "info", message: { formatted: clip(String(message)) } }, ctx);
  send(event);
  return event.event_id;
}

export async function flush(timeout = 2000) {
  if (!pending.size) return true;
  let timer;
  const done = await Promise.race([
    Promise.allSettled([...pending]).then(() => true),
    new Promise((resolve) => (timer = setTimeout(resolve, timeout, false))),
  ]);
  clearTimeout(timer);
  return done;
}
