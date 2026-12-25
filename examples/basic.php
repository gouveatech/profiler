<?php

declare(strict_types=1);

/*
 * Runnable example: profiles one request of a small application with the HTTP Router, the Core Container,
 * a DataLayer connection (SQLite in memory) and the Events dispatcher, then shows that the same wiring is inert
 * outside APP_ENV=local. All data is synthetic. Run: php examples/basic.php
 */

use GouveaTech\Core\Container\Container;
use GouveaTech\Core\Environment\Environment;
use GouveaTech\DataLayer\Connection;
use GouveaTech\DataLayer\ConnectionConfig;
use GouveaTech\Events\EventDispatcher;
use GouveaTech\Events\InstrumentedEventDispatcher;
use GouveaTech\Events\ListenerRegistry;
use GouveaTech\Http\Factory\ResponseFactory;
use GouveaTech\Http\Middleware\MiddlewareQueue;
use GouveaTech\Http\Routing\ControllerResolver;
use GouveaTech\Http\Routing\RouteGroup;
use GouveaTech\Http\Routing\Router;
use GouveaTech\Profiler\Http\ProfilerEndpoint;
use GouveaTech\Profiler\Http\ProfilerMiddleware;
use GouveaTech\Profiler\Http\RouteInfoMiddleware;
use GouveaTech\Profiler\Integration\Events\EventsInstrumentation;
use GouveaTech\Profiler\Integration\Pdo\PdoProfiling;
use GouveaTech\Profiler\Profiler;
use GouveaTech\Profiler\ProfilerConfig;
use GouveaTech\Profiler\Session\SessionInspector;
use GouveaTech\Profiler\Storage\InMemoryProfileStore;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\ServerRequest;
use Psr\Http\Message\ResponseInterface;

require dirname(__DIR__) . '/vendor/autoload.php';

final class OrderPlaced
{
}

/**
 * @param array<string, string> $environment
 * @return array{Profiler, MiddlewareQueue, Router}
 */
function application(array $environment): array
{
    $http = new Psr17Factory();
    $responses = new ResponseFactory($http, $http);
    $container = new Container();
    $container->instance('clock.timezone', 'America/Sao_Paulo');
    $router = new Router($responses, new ControllerResolver($container));

    // Configure the profiler first, then hand the configured instance to every integration.
    $profiler = Profiler::fromEnvironment(
        new Environment($environment),
        new ProfilerConfig(sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'gt-profiler-example'),
        new InMemoryProfileStore(),
    )->withContainer($container)->withRouter($router)
        ->withSession(SessionInspector::fromKeys(static fn (): array => ['user_id', 'csrf_token']));

    $connection = Connection::connect(ConnectionConfig::sqlite(':memory:', PdoProfiling::options($profiler)));
    $connection->executeStatement('CREATE TABLE orders (id INTEGER PRIMARY KEY, customer TEXT, total INTEGER)');
    $connection->executeStatement('INSERT INTO orders (customer, total) VALUES (?, ?), (?, ?)', ['Cliente Exemplo', 1990, 'Outra Cliente', 4500]);

    $listeners = new ListenerRegistry();
    $listeners->addListener(OrderPlaced::class, static function (OrderPlaced $event): void {
    });
    $events = new InstrumentedEventDispatcher(new EventDispatcher($listeners), new EventsInstrumentation($profiler));

    $router->group('', static function (RouteGroup $group) use ($connection, $events, $responses): void {
        $group->get('/orders', static function () use ($connection, $events, $responses): ResponseInterface {
            foreach ($connection->select('SELECT id FROM orders') as $row) {
                $connection->fetchOne('SELECT customer, total FROM orders WHERE id = ?', [$row['id']]);
            }
            $events->dispatch(new OrderPlaced());

            return $responses->html('<!doctype html><html lang="en"><head><title>Orders</title></head><body><h1>Orders</h1></body></html>');
        })->name('orders.index');
    }, [new RouteInfoMiddleware($profiler)]);

    $pipeline = new MiddlewareQueue([
        new ProfilerMiddleware($profiler, $http),
        new ProfilerEndpoint($profiler, $http, $http),
    ]);

    return [$profiler, $pipeline, $router];
}

/** @return array<string, mixed> */
function server(): array
{
    return ['REMOTE_ADDR' => '127.0.0.1', 'REQUEST_TIME_FLOAT' => microtime(true)];
}

[$profiler, $pipeline, $router] = application(['APP_ENV' => 'local']);
$response = $pipeline->handle(new ServerRequest('GET', '/orders?page=1', [], null, '1.1', server()), $router);
$id = $response->getHeaderLine(ProfilerMiddleware::HEADER);
$profile = $profiler->store()?->find($id);
if ($profile === null || !str_contains((string) $response->getBody(), 'gt-profiler-bar')) {
    fwrite(STDERR, "The local request was not profiled.\n");
    exit(1);
}
printf(
    "local: %s %s -> %d, route %s, %d queries (%d repeated statement), %d event, %d container entries\n",
    $profile->method,
    $profile->path,
    $profile->status,
    $profile->routeName ?? 'none',
    $profile->queriesTotal,
    count($profile->repeatedQueries),
    $profile->eventsTotal,
    ($profile->container['definitions'] ?? 0) + ($profile->container['aliases'] ?? 0),
);
$page = $pipeline->handle(new ServerRequest('GET', '/_profiler/' . $id, [], null, '1.1', server()), $router);
printf("local: profile page %d (%s)\n", $page->getStatusCode(), $page->getHeaderLine('Content-Type'));

[$production, $productionPipeline, $productionRouter] = application(['APP_ENV' => 'production']);
$plain = $productionPipeline->handle(new ServerRequest('GET', '/orders', [], null, '1.1', server()), $productionRouter);
$hidden = $productionPipeline->handle(new ServerRequest('GET', '/_profiler', [], null, '1.1', server()), $productionRouter);
if ($production->isEnabled() || $plain->hasHeader(ProfilerMiddleware::HEADER) || str_contains((string) $plain->getBody(), 'gt-profiler-bar') || $hidden->getStatusCode() !== 404) {
    fwrite(STDERR, "The production wiring exposed the profiler.\n");
    exit(1);
}
printf("production: profiler disabled, no header, no toolbar, /_profiler -> %d\n", $hidden->getStatusCode());
