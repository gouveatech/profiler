# gouveatech/profiler for coding agents

- Create one instance with `Profiler::fromEnvironment(Environment::fromProcess(), new ProfilerConfig($absoluteDir))`.
  Call `withContainer()`, `withRouter()` and `withSession()` first, then pass the configured instance to
  `PdoProfiling::options()`, `EventsInstrumentation`, `RouteInfoMiddleware`, `ProfilerMiddleware` and
  `ProfilerEndpoint`.
- Never enable the profiler another way. Never put secrets in route names, event class names or SQL text:
  values must be bound parameters.
- Keep `storagePath` outside the web root and choose a parent with a private NTFS ACL on Windows. Do not expose an
  `APP_ENV=local` application through a public reverse proxy. Requests with common forwarded-client-IP headers are
  denied; the package cannot recover the original peer when a proxy strips them.
- Existing POSIX storage directories must use mode 0700; the store refuses wider group/other permissions. Windows
  inherits the parent NTFS ACL, which the portable PHP filesystem API cannot inspect.
- SQL, text, paths, query keys, session key enumeration, stored JSON and storage directory scans have explicit
  resource caps. One recording is maintained per main execution context or PHP Fiber.
- Put `ProfilerMiddleware` first in the HTTP pipeline. Put `RouteInfoMiddleware` in a router group.
- Tests: `composer check`; browser: `php scripts/browser-check.php <width>`.
- Contract: `manifest.json`. Design: `../ARCHITECTURE.md`. Risks: `../THREAT-MODEL.md`.
