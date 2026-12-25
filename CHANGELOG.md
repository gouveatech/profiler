# Changelog

All notable changes to this package are documented here. The format follows Keep a Changelog and the project uses
Semantic Versioning.

## Unreleased

### Added

- `Profiler::fromEnvironment()`: enabled only when `APP_ENV` is exactly `local`. `allows()` additionally requires an
  allowed `REMOTE_ADDR`.
- `ProfilerConfig`: validated storage path, route prefix, allowed client addresses and limits.
- `ProfilerMiddleware`: records the request, adds the `X-GT-Profile` header and the no-JavaScript bar to complete
  HTML documents.
- `ProfilerEndpoint`: profile list, profile page and stylesheet, with strict security headers. Outside local, for
  other clients or other methods it passes the request to the application.
- `RouteInfoMiddleware` and `RouteTable` for the matched route and the registered patterns of the HTTP Router.
- `ContainerInspector` for Core Container statistics.
- `PdoProfiling` and `ProfilingStatement` for SQL timing through PDO, compatible with DataLayer connections.
- `EventsInstrumentation` for the Events instrumentation contract.
- `SessionInspector` for session key names.
- `Sanitizer` for structural SQL masking, path token masking and key-name redaction, built on the Logging Redactor.
- `FileProfileStore` (atomic writes, pruning, bounded and validated reads) and `InMemoryProfileStore`.
- Real-browser acceptance script for the seven official widths, light and dark.
