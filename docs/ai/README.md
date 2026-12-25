# gouveatech/profiler for coding agents

- Create one instance with `Profiler::fromEnvironment(Environment::fromProcess(), new ProfilerConfig($absoluteDir))`.
  Call `withContainer()`, `withRouter()` and `withSession()` first, then pass the configured instance to
  `PdoProfiling::options()`, `EventsInstrumentation`, `RouteInfoMiddleware`, `ProfilerMiddleware` and
  `ProfilerEndpoint`.
- Never enable the profiler another way. Never put secrets in route names, event class names or SQL text:
  values must be bound parameters.
- Put `ProfilerMiddleware` first in the HTTP pipeline. Put `RouteInfoMiddleware` in a router group.
- Tests: `composer check`; browser: `php scripts/browser-check.php <width>`.
- Contract: `manifest.json`. Design: `../ARCHITECTURE.md`. Risks: `../THREAT-MODEL.md`.
