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
| T3 | Remote access to the pages in local | Exact direct-peer `REMOTE_ADDR` allow-list, loopback by default. Requests with `Forwarded`, `X-Forwarded-For`, `X-Real-IP`, `X-Client-IP`, `CF-Connecting-IP` or `True-Client-IP` are denied. A reverse proxy that strips these headers cannot be distinguished from its client by this package. | `testOnlyAllowedClientAddressesAreProfiledOrServed` |
| T4 | Pages reveal the profiler exists | Blocked requests fall through to the application, with the same status and body as an unmapped path. | endpoint tests, browser production checks |
| T5 | Secrets stored or displayed | Bound values never reach the profiler. Literals are masked. Query values, request headers, cookies, bodies and session values are never stored. Only the validated Content-Type media type is retained; its parameters are discarded. File profiles are redacted again when read. | `testNoSecretReachesTheStoredProfileOrThePages`, `testContentTypeParametersAreNotStored`, `testTamperedStoredProfilesAreRedactedAgainWhenRead` |
| T6 | Path traversal through a profile id | Ids must match `^[a-f0-9]{32}$` before any lookup. Files are found by listing the directory and are never built from input. | storage tests |
| T7 | Tampered or oversized profile files | Reads are bounded by `maxProfileBytes` and validated against the schema. Malformed files are ignored. Oversized untrusted request inputs are omitted before parsing. | `testLookupsCannotLeaveTheDirectoryAndCorruptFilesAreIgnored`, `testOversizedFilesAreNotRead`, `testOversizedSqlIsOmittedBeforeParsing`, `testQueryKeysAreExtractedWithoutMaterializingValuesAndOversizedQueriesAreOmitted` |
| T8 | XSS on the pages | Every value is escaped with `htmlspecialchars` (`ENT_QUOTES`, `ENT_SUBSTITUTE`). The CSP is `script-src 'none'`. There is no inline style or script. | `testRenderedValuesAreEscaped`, browser `scripts === 0` |
| T9 | Code execution through diagnostic parameters | The endpoint reads no query parameter and accepts only GET and HEAD. Nothing changes state. | `testPagesAcceptNoStateChangingMethodsAndIgnoreQueryParameters` |
| T10 | Clickjacking, caching, indexing | `X-Frame-Options: DENY`, `frame-ancestors 'none'`, `Cache-Control: no-store`, `X-Robots-Tag: noindex`, `Referrer-Policy: no-referrer`. | endpoint and browser header checks |
| T11 | Memory or disk exhaustion | SQL, free text, paths and key enumeration are bounded before expensive parsing; stored JSON and directory entries are bounded. POSIX storage directories must be 0700 and profile files are 0600. Writers are serialized so concurrent saves preserve the configured profile limit. | `LifecycleTest` limits and memory test, compaction test, sanitizer input-bound tests, `testSessionKeyEnumerationStopsAtItsResourceLimit`, `testStorageDirectoryPermissionsFailClosedOnPosixAndDeferToNtfsOnWindows`, `testConcurrentWritersWaitForTheStoreLock` |
| T12 | State leaking between requests in workers | Each Fiber has its own recorder; records outside the current execution context are dropped. Nested requests in one context do not replace the outer one. | `testNothingLeaksBetweenRequests`, `testNestedRequestsDoNotReplaceTheOuterRecording`, `testConcurrentFibersKeepRequestContextsIndependent` |
| T13 | Profiler failure breaks the application | Storage and rendering errors are caught. Application exceptions are re-thrown unchanged. | `testStorageFailuresNeverReachTheApplication`, `testApplicationExceptionsAreRecordedAndRethrownUnchanged` |
| T14 | Storage directory symlink or occupied path | Existing symbolic links and junctions anywhere in the path are refused. An occupied path disables storage without touching the file. | `testAnOccupiedStoragePathOnlyDisablesStorage`, `testASymbolicLinkStorageDirectoryIsRefused`, `testAStoragePathBelowASymbolicLinkAncestorIsRefused` (physical link checks run on Ubuntu; Windows may lack link privilege) |

## Residual risks

- Free-text redaction is pattern-based. A secret written directly into an exception message, route name or path in
  an unusual format can survive. Keep secrets in bound parameters.
- On Windows, directory mode `0700` is not enforced by `mkdir`. Profiles inherit the parent directory's access
  control list. POSIX file mode does not replace NTFS ACL controls. Keep the storage directory outside the web
  root and inside a directory whose ACL is private to the developer.
- The package sees the direct socket peer only. If a local app is placed behind a reverse proxy that strips client
  IP headers, the Profiler cannot tell the proxy's public clients from the proxy itself. Do not expose an
  `APP_ENV=local` application through a public reverse proxy.
- `SessionInspector::native()` reads process `$_SESSION`. Fiber-based long-running applications must provide
  request-scoped session key names with `SessionInspector::fromKeys()`; the package cannot infer a framework's
  tenant session context.
- Anyone with local access to an allowed address can read the profiles. That is the intended audience.
