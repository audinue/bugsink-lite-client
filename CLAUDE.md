# bugsink-lite-client

Public repo (github.com/audinue/bugsink-lite-client). Minimal Sentry envelope reporters for Bugsink Lite, one per language. Replaces `@sentry/bun`, `@sentry/node`, `sentry-go` and `sentry/sentry` in the personal apps.

## Layout

- `index.js` + `index.d.ts`: JS client for Bun and Node (ESM, root `package.json`, installed with `bun add github:audinue/bugsink-lite-client`). API mirrors the subset of `@sentry/*` the apps use: `init`, `captureException(error, { level, tags, extra, user, fingerprint })`, `captureMessage(message, level | context)`, `flush`.
- `go/`: Go module `github.com/audinue/bugsink-lite-client/go` (`Init`, `CaptureException`, `CaptureMessage`, `Recover`, `Flush`). Consumers pin a pseudo-version with `go get github.com/audinue/bugsink-lite-client/go@main`.
- `php/bugsink.php`: namespaced functions `Bugsink\init`, `captureException`, `captureMessage`, autoloaded through `composer.json` `files`.

## Rules

- No dependencies, standard library only.
- Keep the APIs and limits of the three clients aligned; bump the version constant in every client together.
- Envelope goes to `<scheme>://<host>/api/<project>/envelope/` with `X-Sentry-Auth` `sentry_key`. Bugsink Lite reads `event`/`error` items only.
- Every buffer is capped (in-flight events, frames, causes, string length, source cache) so error floods cannot exhaust memory.
- Users of this client: browse, inkboard, journal, mac-mcp, mgeko-bookmark-notifier, notify, probe, ytm, top-sites, mdbooks (Node), stats (Go), stories (PHP).

## Testing

No test suite. Run Bugsink Lite locally (`PORT=8765 DATABASE_PATH=<tmp> ADMIN_PASSWORD=x bun src/server.ts`), insert a project, and send from one-off scripts in Bun, Node, Go and PHP; check `events` in the SQLite file.
