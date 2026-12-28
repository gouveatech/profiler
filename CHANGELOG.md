# Changelog

All notable changes to this package are documented here. The format follows Keep a Changelog and the project uses
Semantic Versioning.

## 0.2.0 — 2026-12-28

### Changed

- The license is now source-available under MIT + Commons Clause 1.0 + GouveaTech Commercial Integration and Attribution Addendum 1.0. The published `v0.1.0` release remains under its original MIT terms.
- Updated the supported stable GouveaTech runtime dependencies to Core, HTTP and Logging `^0.2.0`; optional DataLayer and Events development integrations now use `^0.3.0` and `^0.2.0`.
- Runtime APIs and behavior are unchanged.

## 0.1.0 — 2026-12-26

First stable release. It contains the P1 implementation (GT-FRAMEWORK-072) and the corrections of the independent
P2 audit (GT-FRAMEWORK-075, approved functional commit `f867487f0536888e874e024aa51f82e298ec05c8`).

### P2 audit (GT-FRAMEWORK-075)

- Fixed: query strings were materialized with `parse_str()` (16 MiB exhausted memory); only names are extracted
  and query strings over 16 KiB are omitted.
- Fixed: SQL over 4 KiB was scanned before truncation, and nested block comments could leak a literal.
- Fixed: hostile stored JSON was expanded before validation; bytes, strings and structural tokens are bounded first.
- Fixed: interleaved requests in PHP Fibers shared one recorder; state is now kept per Fiber.
- Fixed: requests through a loopback proxy were allowed; common forwarded-client headers now deny access.
- Fixed: long paths could keep part of an opaque token; the store accepted relative paths, wrappers and `..`.
- Fixed: a symbolic link in an ancestor of the storage path was followed.
- Fixed: profile files could be group/world readable on POSIX; open directories now fail closed.
- Fixed: short writes and unchecked flushes; the previous profile was removed before the new one was published.
- Fixed: concurrent writers could exceed `maxProfiles`; writers are serialized with a lock file.
- Fixed: directory listing and key enumeration were unbounded.
- Fixed: `Content-Type` parameters were stored, and tampered stored profiles were displayed without redaction.

### P1 (GT-FRAMEWORK-072)

#### Added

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
