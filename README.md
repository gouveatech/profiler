# gouveatech/profiler

Local-only profiler for PHP applications built with the GouveaTech Framework.

It records the boot and request time, the matched route and the route table, container statistics, SQL statements
with their timing, dispatched events and session key names. Repeated statements are grouped, which shows N+1
patterns. Each request is saved as a redacted profile and shown on plain HTML pages that need no JavaScript.

The profiler only runs when `APP_ENV` is exactly `local` **and** the client address is allowed. In every other case
it records nothing, writes nothing, adds no header or toolbar, and its pages behave as if they did not exist.

> Current version: **0.2.0 source-available release** ([release notes](docs/RELEASE-NOTES-v0.2.0.md)). The published
> `v0.1.0` release remains under its original MIT terms.

## Requirements

- PHP `>=8.1 <8.6` with `ext-json`.
- `gouveatech/core ^0.2.0`, `gouveatech/http ^0.2.0` and `gouveatech/logging ^0.2.0`, plus the PSR-7, PSR-15 and
  PSR-17 interfaces.
- Optional: `ext-pdo` with `gouveatech/datalayer ^0.3.0` (SQL) and `gouveatech/events ^0.2.0` (events).

No Node.js, React or other front-end build is involved.

## Installation

```bash
composer require --dev gouveatech/profiler:^0.2
```

Install it as a development dependency. Even if it reaches production, the environment gate keeps it disabled.

## Usage

Configure the profiler once, then give the configured instance to every integration:

```php
use GouveaTech\Core\Environment\Environment;
use GouveaTech\DataLayer\Connection;
use GouveaTech\DataLayer\ConnectionConfig;
use GouveaTech\Events\InstrumentedEventDispatcher;
use GouveaTech\Profiler\Http\ProfilerEndpoint;
use GouveaTech\Profiler\Http\ProfilerMiddleware;
use GouveaTech\Profiler\Http\RouteInfoMiddleware;
use GouveaTech\Profiler\Integration\Events\EventsInstrumentation;
use GouveaTech\Profiler\Integration\Pdo\PdoProfiling;
use GouveaTech\Profiler\Profiler;
use GouveaTech\Profiler\ProfilerConfig;
use GouveaTech\Profiler\Session\SessionInspector;

$storageRoot = PHP_OS_FAMILY === 'Windows' ? getenv('LOCALAPPDATA') : sys_get_temp_dir();
if (!is_string($storageRoot) || $storageRoot === '') {
    throw new RuntimeException('A private local profiler storage directory is required.');
}
$storagePath = $storageRoot . DIRECTORY_SEPARATOR . 'GouveaTech' . DIRECTORY_SEPARATOR . 'Profiler';

$profiler = Profiler::fromEnvironment(
    Environment::fromProcess(),
    new ProfilerConfig($storagePath),                // outside the web root; verify the parent ACL on Windows
)
    ->withContainer($container)                     // gouveatech/core Container
    ->withRouter($router)                           // gouveatech/http Router
    ->withSession(SessionInspector::native());      // key names only

// SQL: pass the options to the DataLayer connection (empty array when disabled).
$connection = Connection::connect(ConnectionConfig::mysql(/* ... */, options: PdoProfiling::options($profiler)));

// Events: wrap the dispatcher.
$events = new InstrumentedEventDispatcher($dispatcher, new EventsInstrumentation($profiler));

// Matched route: add the middleware to a router group.
$router->group('', $routes, [new RouteInfoMiddleware($profiler)]);

// HTTP pipeline: the profiler middleware first, then the pages.
$pipeline = new MiddlewareQueue([
    new ProfilerMiddleware($profiler, $psr17),
    new ProfilerEndpoint($profiler, $psr17, $psr17),
]);
```

Open any page of the application from `127.0.0.1` or `::1`. A small bar at the end of complete HTML pages links to
the profile, and every profiled response carries an `X-GT-Profile: <id>` header. The pages are:

| Path | Content |
|---|---|
| `/_profiler` | latest profiles |
| `/_profiler/{id}` | one profile: summary, exceptions, request, route, SQL, events, container, session |
| `/_profiler/profiler.css` | stylesheet of the pages and the bar |

`examples/basic.php` runs the complete wiring with synthetic data and shows the production behaviour.

## Configuration

| Option | Default | Meaning |
|---|---|---|
| `storagePath` | required | absolute local directory outside the web root, created on the first write |
| `routePrefix` | `/_profiler` | one to four lower-case path segments |
| `allowedClientIps` | `['127.0.0.1', '::1']` | exact direct peer `REMOTE_ADDR` values; requests with common forwarded-client-IP headers are denied |
| `maxProfiles` | 50 | profiles kept; the oldest are removed |
| `maxQueries` / `maxEvents` | 500 / 500 | entries kept per request; totals stay exact |
| `maxProfileBytes` | 1 MiB | larger profiles are compacted, then refused |
| `injectToolbar` | `true` | add the bar to complete, uncompressed HTML documents |
| `maxToolbarBodyBytes` | 5 MiB | larger HTML documents are left untouched |

Invalid values raise `InvalidProfilerConfigurationException`. If the application runs in a container, add the
address the requests come from (for example the Docker gateway) to `allowedClientIps`. Do not publish an
`APP_ENV=local` application through a public reverse proxy: the Profiler cannot recover the original peer address
when a proxy strips forwarding headers.

SQL over 4 KiB, free text over its field limit, paths over 1 KiB, and query strings over 16 KiB are omitted before
parsing. Query values are skipped without `parse_str()`. One request can be recorded per main execution context or
PHP Fiber; nested calls in the same context remain part of its outer request. Session key enumeration stops after
10,000 entries to keep hostile or unusually large session stores from blocking the request. Only the media type
from `Content-Type` is retained; parameters such as boundaries and credentials are discarded. Profiles loaded
from files are redacted again before display.

`SessionInspector::native()` reads the active process `$_SESSION`. In a long-running Fiber server, provide
request-scoped key names through `SessionInspector::fromKeys()` so each profile uses the current request context.
On POSIX, an existing storage directory must be private to its owner (mode 0700); reads and writes fail closed
when group or other permission bits are present. Windows ACLs are not available through portable PHP filesystem
metadata, so the store inherits the parent NTFS ACL and the application must use a private directory.

## What is recorded, and what is not

| Area | Recorded | Never recorded |
|---|---|---|
| Request | method, path, query parameter names, status, content type | query values, headers, cookies, body, client address |
| Path | the path with token-like segments replaced by `{redacted}` | reset tokens and similar opaque segments |
| Route | name, parameter names, registered patterns | parameter values, handlers, middleware objects |
| SQL | statement text with every literal, number and comment masked, time, number of bound values, error class | bound values, result rows |
| Events | event class, dispatch time | event payloads |
| Container | counts by kind and lifetime, frozen flag, active scopes, up to 100 service ids | services, instances |
| Session | active flag, number of keys, key names (sensitive names masked) | values, session id |
| Exceptions | class, redacted message, file and line | arguments, stack frames |

Free text (paths, messages, names) also passes through the `gouveatech/logging` Redactor: bearer tokens, JWTs, URL
credentials, `key=value` secrets and well-known token formats are replaced.

## Limitations

- Only prepared statements executed through PDO are timed. `PDO::exec()`, `PDO::query()` and statements that fail
  while being prepared are not recorded.
- The matched route needs `RouteInfoMiddleware` inside the router, because the Router sets the route attributes on
  the request it hands to route middleware.
- Boot time is measured from `REQUEST_TIME_FLOAT`. When that value is missing or implausible, boot and total time
  are shown as unknown.
- One request is recorded at a time per execution context (the main context or each PHP Fiber). A nested request
  inside a recorded one is not recorded separately; its statements count towards the outer request.
- The profile pages are English only.
- The bar uses its own colours. It does not depend on the Design System.
- Free-text redaction is pattern-based. A secret in an unusual format inside free text (messages, paths, names)
  can survive; no absolute protection is claimed for free text.
- `SessionInspector::native()` reads the process `$_SESSION`. Fiber-based servers must supply request-scoped key
  names with `SessionInspector::fromKeys()`.
- On Windows the store inherits the parent NTFS ACL, which portable PHP cannot inspect; keep the directory private.
  On POSIX only group/other mode bits are checked, not extended ACLs.
- Symbolic links are checked before each operation. A local attacker able to swap path components concurrently can
  still race the checks; the storage directory must be private.
- Never expose an `APP_ENV=local` application through a public reverse proxy (see Configuration).
- The browser checks are not a WCAG certification, and no physical device or screen-reader testing was done.
- The profiler is a development tool. It is not a production monitoring or APM system.

## Quality

```bash
composer check                     # validate, lint, PHPUnit, PHPStan max, audit, example
php scripts/browser-check.php 390  # real Chrome at one of 1920, 1440, 1024, 768, 430, 390, 360
```

See [docs/ARCHITECTURE.md](docs/ARCHITECTURE.md), [docs/THREAT-MODEL.md](docs/THREAT-MODEL.md) and
[SECURITY.md](SECURITY.md).

## License

Starting with `v0.2.0`, this package is source-available under the MIT License,
Commons Clause 1.0 and GouveaTech Commercial Integration and Attribution
Addendum 1.0. The terms permit free use, modification and integration in
commercial software and SaaS, while restricting sale of the library itself or
a substantially equivalent derivative. Retain the included copyright,
license and attribution notices. This combined license is not approved by the
Open Source Initiative.

The published `v0.1.0` release remains under its original MIT terms. See
[LICENSE](LICENSE) for the complete terms for this version.
