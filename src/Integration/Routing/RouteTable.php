<?php

declare(strict_types=1);

namespace GouveaTech\Profiler\Integration\Routing;

use GouveaTech\Http\Routing\Router;
use GouveaTech\Profiler\Redaction\Sanitizer;

/**
 * The registered route patterns of an HTTP Router: method, path pattern and name. Handlers, middleware objects
 * and constraint regexes are not exposed.
 *
 * @phpstan-import-type RouteRow from \GouveaTech\Profiler\Profile\Profile
 */
final class RouteTable
{
    public const MAX_ROUTES = 300;

    public function __construct(private readonly Router $router)
    {
    }

    /** @return array{routes: list<RouteRow>, total: int} */
    public function inspect(Sanitizer $sanitizer): array
    {
        $routes = [];
        $total = 0;
        foreach ($this->router->routes() as $route) {
            ++$total;
            if (count($routes) >= self::MAX_ROUTES) {
                continue;
            }
            $name = $route->routeName();
            $routes[] = [
                'method' => $sanitizer->text($route->method, 16),
                'path' => $sanitizer->text($route->path, 512),
                'name' => $name === null ? null : $sanitizer->text($name, 256),
            ];
        }

        return ['routes' => $routes, 'total' => $total];
    }
}
