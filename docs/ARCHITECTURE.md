# Architecture

## Position in the framework

The profiler belongs to Wave 2, lane 2D (developer experience), of the GouveaTech Framework. It follows the official
technical sequence:
- required: `core`, `http`, `logging`;
- optional: `datalayer`, `events`.

`cache` and `mvc` are listed as possible integrations in the sequence. P1 does not need them: the PDO integration
covers any PDO connection, and the pages are plain PSR-15 middleware. The UI and Assets packages are not used. The
bar and pages ship their own small stylesheet, so the profiler adds no mandatory front-end dependency.

## Flow of one request

```
SAPI ─▶ ProfilerMiddleware ─▶ ProfilerEndpoint ─▶ application (Router ─▶ RouteInfoMiddleware ─▶ handler)
            │ begin()                                   │ PDO ProfilingStatement, EventsInstrumentation
            │                                           ▼
            │                                    Profiler::record*()  ─▶ ProfileRecorder (sanitizes on arrival)
            ▼ end()
       ProfileRecorder::finish() ─▶ Profile (immutable, redacted) ─▶ ProfileStoreInterface::save()
            │
            └─▶ X-GT-Profile header + bar (complete HTML only)
```

1. `Profiler::fromEnvironment()` evaluates `EnvironmentGate` once. Anything other than `APP_ENV=local` produces a
   permanently disabled instance.
2. `begin()` starts a `ProfileRecorder` only when four conditions hold:
   - the profiler is enabled;
   - `REMOTE_ADDR` is allowed;
   - the path is not a profiler page;
   - no request is already being recorded in the current execution context.
3. Collectors call `Profiler::recordQuery()`, `recordEvent()`, `recordRoute()` and `recordException()`. The recorder
   sanitizes each value immediately and keeps bounded lists. Calls without an active recording are dropped.
4. `end()` builds the `Profile`, adds the route table, the container statistics and the session key names, and
   saves it. Storage errors are swallowed: the application response is never affected.

## Components

| Component | Role |
|---|---|
| `Environment\EnvironmentGate` | exact `APP_ENV=local` check through the Core `Environment` |
| `ProfilerConfig` | validated, immutable settings |
| `Profiler` | gate, client check, recording lifecycle, integration hub |
| `Profile\ProfileRecorder` | per-request bounded collection |
| `Profile\Profile` | immutable redacted profile; schema-validated `fromArray()` |
| `Redaction\Sanitizer` | structural SQL masking, path tokens, key names, Logging `Redactor` patterns |
| `Integration\Pdo\PdoProfiling`, `ProfilingStatement` | `PDO::ATTR_STATEMENT_CLASS` instrumentation |
| `Integration\Events\EventsInstrumentation` | `DispatchInstrumentationInterface` implementation |
| `Integration\Core\ContainerInspector` | statistics from `Container::inspect()` |
| `Integration\Routing\RouteTable` | patterns from `Router::routes()` |
| `Http\RouteInfoMiddleware` | matched route from the Router request attributes |
| `Session\SessionInspector` | native or custom session key names |
| `Storage\FileProfileStore`, `InMemoryProfileStore` | bounded storage |
| `Http\ProfilerMiddleware`, `Http\ProfilerEndpoint`, `View\PanelRenderer` | HTTP surface and HTML |

## Decisions

- **SQL without changing DataLayer.** `Connection` is final and creates its own PDO. Its `ConnectionConfig` already
  accepts extra PDO options, so `PDO::ATTR_STATEMENT_CLASS` routes prepared statements through
  `ProfilingStatement`. When disabled, `PdoProfiling::options()` returns an empty array and production connections
  are unchanged.
- **Sanitize on arrival.** Raw SQL, messages and names live only for the duration of the record call. Profiles in
  memory, on disk and on screen contain the same redacted data.
- **Fiber-local request state.** Each PHP Fiber has an independent recorder. Nested calls in the same Fiber stay
  attached to its outer request; the main execution context remains independent. Context entries use weak Fiber
  keys and disappear when the Fiber is released.
- **Session integration.** `SessionInspector::native()` reads the active process `$_SESSION` key names. In a
  long-running Fiber server, use `SessionInspector::fromKeys()` with the framework's request-scoped session keys.
- **Bound hostile input before parsing.** SQL over 4 KiB, free text over its field limit, paths over 1 KiB and
  query strings over 16 KiB are replaced with fixed omission markers. Query values are skipped without calling
  `parse_str()` or creating a value map.
- **Bound key enumeration.** Session and generic key iterables stop after 10,000 candidates; session key counts
  beyond this cap are reported as 10,000.
- **Storage path and files.** Direct store construction requires an absolute local path without parent segments;
  existing symlink or junction components are refused. Writers are serialized with a process-shared file lock,
  and a profile is published by atomic rename only after a complete write. POSIX storage directories must be
  private (0700), and profile files are created with mode 0600 even when the directory already exists. Windows
  inherits the parent NTFS ACL, which portable PHP cannot inspect. Loaded JSON is complexity bounded, schema
  checked and redacted again before it reaches a page.
- **Response type.** The profiler retains only a validated media type, never `Content-Type` parameters such as
  credentials or multipart boundaries.
- **SQL masking is structural.** Literals, numbers, comments, dollar-quoted bodies and non-identifier quoted values
  become `?`. The free-text Redactor is not applied to SQL, because its `key=value` rule would hide placeholders.
- **Pages fall through.** The endpoint never answers 403 or 404 for a blocked request. It calls the next handler,
  so the application answers as if the prefix were not mapped.
- **No JavaScript.** The bar is a link and the pages are server-rendered tables under
  `Content-Security-Policy: script-src 'none'`.
- **Boot time from the SAPI.** `REQUEST_TIME_FLOAT` marks the process start of the request. The profiler needs no
  global timer, so nothing static survives between requests.

## Contracts for later components

The profile schema (version 1, `Profile::toArray()`) is the stable data contract. A later admin panel, a DevTools
MCP server or an export command can read profiles through `ProfileStoreInterface` without knowing the file format.
They must keep the same guard: `Profiler::allows()` before serving anything.
