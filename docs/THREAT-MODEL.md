# Threat model

## Assets

- Secrets that pass through a request: passwords, tokens, cookies, API keys, session data and SQL values.
- Personal data of synthetic or real users that appears in requests or queries.
- The internal structure of the application: routes, services and SQL.

## Trust boundaries

- The process environment is trusted. It is read through the Core `Environment`, which ignores `HTTP_*`
  variables derived from requests.
- Everything in the HTTP request is untrusted: path, query, headers, cookies, body and `REQUEST_TIME_FLOAT`.
- The storage directory is treated as untrusted on read: another process may change it.

## Threats and controls

| # | Threat | Control | Evidence |
|---|---|---|---|
| T1 | The profiler runs in production | `EnvironmentGate` accepts only the exact string `local`. Missing, empty, other case, padded, NUL-suffixed and other names all disable it. A disabled instance has no store, no PDO options and no recording. | `EnvironmentProtectionTest` (17 environments), browser production server |
| T2 | APP_ENV is injected through a request | `Environment::fromProcess()` ignores `HTTP_*`. The gate reads only the `APP_ENV` name. | `testProcessEnvironmentIgnoresRequestHeaderVariables`, `request header variable` case |
| T3 | Remote access to the pages in local | Exact `REMOTE_ADDR` allow-list, loopback by default. `X-Forwarded-For` and `X-Real-IP` are ignored. | `testOnlyAllowedClientAddressesAreProfiledOrServed` |
| T4 | Pages reveal the profiler exists | Blocked requests fall through to the application, with the same status and body as an unmapped path. | endpoint tests, browser production checks |
| T5 | Secrets stored or displayed | Bound values never reach the profiler. Literals are masked. Query values, headers, cookies, bodies and session values are never read. Paths, names and messages pass through the Logging Redactor. | `testNoSecretReachesTheStoredProfileOrThePages` (9 secrets, file and HTML) |
| T6 | Path traversal through a profile id | Ids must match `^[a-f0-9]{32}$` before any lookup. Files are found by listing the directory and are never built from input. | storage tests |
| T7 | Tampered or oversized profile files | Reads are bounded by `maxProfileBytes` and validated against the schema. Malformed files are ignored. | `testLookupsCannotLeaveTheDirectoryAndCorruptFilesAreIgnored`, `testOversizedFilesAreNotRead` |
| T8 | XSS on the pages | Every value is escaped with `htmlspecialchars` (`ENT_QUOTES`, `ENT_SUBSTITUTE`). The CSP is `script-src 'none'`. There is no inline style or script. | `testRenderedValuesAreEscaped`, browser `scripts === 0` |
| T9 | Code execution through diagnostic parameters | The endpoint reads no query parameter and accepts only GET and HEAD. Nothing changes state. | `testPagesAcceptNoStateChangingMethodsAndIgnoreQueryParameters` |
| T10 | Clickjacking, caching, indexing | `X-Frame-Options: DENY`, `frame-ancestors 'none'`, `Cache-Control: no-store`, `X-Robots-Tag: noindex`, `Referrer-Policy: no-referrer`. | endpoint and browser header checks |
| T11 | Memory or disk exhaustion | Per-request caps on queries, events and exceptions, with exact totals. At most `maxProfiles` files, each at most `maxProfileBytes`, compacted first. | `LifecycleTest` limits and memory test, compaction test |
| T12 | State leaking between requests in workers | Records outside a recording are dropped. `end()` and `abandon()` always clear. Nested requests do not replace the outer one. | `testNothingLeaksBetweenRequests`, `testNestedRequestsDoNotReplaceTheOuterRecording` |
| T13 | Profiler failure breaks the application | Storage and rendering errors are caught. Application exceptions are re-thrown unchanged. | `testStorageFailuresNeverReachTheApplication`, `testApplicationExceptionsAreRecordedAndRethrownUnchanged` |
| T14 | Storage directory symlink or occupied path | Symbolic links are refused. An occupied path disables storage without touching the file. | `testAnOccupiedStoragePathOnlyDisablesStorage`, `testASymbolicLinkStorageDirectoryIsRefused` (runs on Ubuntu; Windows without the privilege cannot create the link) |

## Residual risks

- Free-text redaction is pattern-based. A secret written directly into an exception message, route name or path in
  an unusual format can survive. Keep secrets in bound parameters.
- On Windows, directory mode `0700` is not enforced by `mkdir`. Profiles inherit the parent directory's access
  control list. Keep the storage directory outside the web root and inside the project's private area.
- Anyone with local access to an allowed address can read the profiles. That is the intended audience.
