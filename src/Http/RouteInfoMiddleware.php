<?php

declare(strict_types=1);

namespace GouveaTech\Profiler\Http;

use GouveaTech\Http\Routing\Route;
use GouveaTech\Profiler\Profiler;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Records the matched route of the HTTP Router. The Router sets the route attributes on the request it passes to
 * route middleware, so this middleware belongs to a route or group:
 *
 *     $router->group('', $routes, [new RouteInfoMiddleware($profiler)]);
 *
 * The route name and the parameter names are kept; parameter values are never recorded.
 */
final class RouteInfoMiddleware implements MiddlewareInterface
{
    public function __construct(private readonly Profiler $profiler)
    {
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        if ($this->profiler->isRecording()) {
            $name = $request->getAttribute(Route::ATTRIBUTE_NAME);
            $parameters = $request->getAttribute(Route::ATTRIBUTE_PARAMETERS);
            $this->profiler->recordRoute(is_string($name) ? $name : null, is_array($parameters) ? array_keys($parameters) : []);
        }

        return $handler->handle($request);
    }
}
