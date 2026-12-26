# gouveatech/profiler v0.1.0

First stable release of the GouveaTech Profiler for PHP 8.1–8.5 (MIT). It records boot and request timing, the
matched route and route table, container statistics, SQL statements with timing, dispatched events and session key
names. Each request is saved as a redacted profile and shown on plain HTML pages that need no JavaScript.

## Highlights

- `Profiler::fromEnvironment()`, `ProfilerMiddleware` (header `X-GT-Profile` and a no-JavaScript bar) and
  `ProfilerEndpoint` (`/_profiler`, `/_profiler/{id}`, stylesheet).
- Integrations: `RouteInfoMiddleware`, `ContainerInspector`, `PdoProfiling` for prepared statements (DataLayer
  compatible), `EventsInstrumentation` and `SessionInspector`.
- `FileProfileStore` with serialized, bounded and validated storage, and `InMemoryProfileStore`.
- The runtime needs only Core, HTTP, Logging and the PSR interfaces. DataLayer and Events are optional.

## Guarantees

- **Local only.** The profiler is enabled only when `APP_ENV` is exactly the string `local`. Missing, empty,
  other-case, padded and NUL-suffixed values disable it. `APP_ENV` injected through request headers (`HTTP_*`) is
  ignored. In production or staging nothing is recorded or written: there is no storage, no header, no toolbar,
  and the pages fall through to the application as unknown paths.
- **Allowed clients only.** The direct peer `REMOTE_ADDR` must be in `allowedClientIps` (loopback by default).
  Requests carrying `Forwarded`, `X-Forwarded-For`, `X-Real-IP`, `X-Client-IP`, `CF-Connecting-IP` or
  `True-Client-IP` are refused.
- **No secret values.** The profiler never stores bound SQL values, query values, headers, cookies, bodies, session
  values or the session id. SQL literals, numbers and comments are masked, and token-like path segments are
  redacted. Only the `Content-Type` media type is kept. Stored profiles are redacted again when read.
- **Bounded inputs.** These limits apply before any expensive parsing:
  - SQL over 4 KiB, paths over 1 KiB and query strings over 16 KiB are omitted;
  - stored JSON is bounded before decoding;
  - directory listing and key enumeration are capped.
- **Safe storage:**
  - the storage path must be an absolute local path;
  - symbolic links anywhere in the path are refused;
  - on POSIX, files are 0600 and an open directory fails closed;
  - writes are complete and published by rename;
  - concurrent writers are serialized and keep `maxProfiles`.
- **Fibers.** Interleaved requests in PHP Fibers keep separate profiles.

## Known limitations

- **Free-text redaction is pattern-based.** It is not absolute protection: a secret in an unusual format in free
  text can survive.
- **Do not expose a local environment to a public proxy.** A reverse proxy that strips forwarding headers looks
  like the direct client, so the allow-list cannot protect an `APP_ENV=local` application published that way.
- **Sessions.** `SessionInspector::native()` reads the process `$_SESSION`. Fiber servers must supply request
  session keys with `SessionInspector::fromKeys()`.
- **Directory permissions.**
  - On Windows, the store inherits the parent NTFS ACL, which portable PHP cannot inspect.
  - On POSIX, only group/other mode bits are checked.
- **Filesystem races.** A local attacker able to swap path components concurrently can race the symbolic-link
  checks; keep the directory private.
- Only prepared PDO statements are timed; `PDO::exec()`, `PDO::query()` and failed prepares are not recorded.
- No WCAG certification and no physical-device or screen-reader testing.

## Verification

- The independent audit GT-FRAMEWORK-075 approved functional commit `f867487f0536888e874e024aa51f82e298ec05c8`
  after fixing thirteen findings (D1–D13). They covered memory limits, SQL comment redaction, hostile JSON, Fiber
  isolation, proxy headers, path tokens, ancestor symbolic links, POSIX permissions, interrupted writes, concurrent
  writers, directory and key bounds, and tampered profiles.
- CI: 106 tests and 830 assertions on PHP 8.1–8.5 × Ubuntu and Windows. Further jobs cover:
  - the minimal runtime with the standard and authoritative autoloaders;
  - real Chrome at 1920, 1440, 1024, 768, 430, 390 and 360 px with light and dark themes, keyboard flow, no
    JavaScript and inert production;
  - Code Audit and Git metadata.
- After publication, a separate workflow installs `0.1.0` from Packagist and runs the tag suite, the browser checks
  and the production checks against the distributed package.

## Requirements

- PHP `>=8.1 <8.6` with `ext-json`.
- `gouveatech/core ^0.1.0`, `gouveatech/http ^0.1.0`, `gouveatech/logging ^0.1.0`, PSR-7, PSR-15 and PSR-17.
- Optional: `ext-pdo` with `gouveatech/datalayer`, and `gouveatech/events`.
