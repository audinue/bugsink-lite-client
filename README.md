# bugsink-lite-client

Tiny error reporters for [Bugsink Lite](https://github.com/audinue/bugsink-lite) and any Sentry-compatible server. They speak the Sentry envelope protocol, have no dependencies and cost a few hundred KB of memory instead of the 40 MB that `@sentry/bun` takes.

What you get: exceptions with cause chains, stack traces with source context, messages, levels, tags, extra, user, fingerprint, release and environment, plus uncaught error capture. No tracing, breadcrumbs, sessions or replays.

## JavaScript (Bun and Node 20+)

```sh
bun add github:audinue/bugsink-lite-client
```

```js
import * as Sentry from "bugsink-lite-client";

Sentry.init({ dsn: process.env.SENTRY_DSN, release: "1.2.3" });
Sentry.captureException(error, { tags: { operation: "sync" }, extra: { id }, user: { email } });
Sentry.captureMessage("Disk almost full", "warning");
await Sentry.flush();
```

Options: `dsn`, `environment` (`SENTRY_ENVIRONMENT`, default `production`), `release` (`SENTRY_RELEASE`), `serverName`, `tags`, `timeout` (ms, default 5000), `captureUncaught` (default `true`: reports `uncaughtException` then exits with code 1, reports `unhandledRejection` and keeps running).

## Go

```sh
go get github.com/audinue/bugsink-lite-client/go@main
```

```go
import bugsink "github.com/audinue/bugsink-lite-client/go"

bugsink.Init(bugsink.Options{Dsn: os.Getenv("SENTRY_DSN")})
bugsink.CaptureException(err, bugsink.Context{Tags: map[string]string{"context": "sync"}, User: &bugsink.User{Email: email}})
bugsink.CaptureMessage("Disk almost full", bugsink.Context{Level: "warning"})
defer bugsink.Recover()
bugsink.Flush(5 * time.Second)
```

Sending is asynchronous; call `Flush` before exiting.

## PHP 8.1+

```json
{
    "repositories": [{ "type": "vcs", "url": "https://github.com/audinue/bugsink-lite-client" }],
    "require": { "audinue/bugsink-lite-client": "dev-main" }
}
```

```php
Bugsink\init(['dsn' => getenv('SENTRY_DSN')]);
Bugsink\captureException($error, ['tags' => ['context' => 'sync']]);
Bugsink\captureMessage('Disk almost full', 'warning');
```

`init` installs exception, error and shutdown handlers. Warnings and notices are reported; deprecations are not (`error_types` option). Sending is synchronous with a 3 s timeout, at most 30 events a minute per process. The Cloudflare Access email header fills `user.email` when present.

## Python 3.8+

```sh
pip install https://codeload.github.com/audinue/bugsink-lite-client/tar.gz/main
```

```python
import bugsink_lite_client as sentry_sdk

sentry_sdk.init(dsn=os.environ.get("SENTRY_DSN"))
sentry_sdk.capture_exception(error, tags={"context": "sync"}, user={"email": email})
sentry_sdk.capture_message("Disk almost full", level="warning")
sentry_sdk.flush(5)
```

Sending runs on daemon threads. `init` hooks `sys.excepthook` and `threading.excepthook`; `capture_exception()` with no argument reports the exception being handled.

## Limits

Every client caps in-flight or per-minute events, frame counts, cause depth, string length and cached source files, so a flood of errors cannot exhaust memory.
