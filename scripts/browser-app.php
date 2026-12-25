<?php

declare(strict_types=1);

/*
 * Router script for `php -S` used by scripts/browser-check.php. It wires a small synthetic application exactly
 * as a project would: APP_ENV comes from the process environment through the Core Environment, profiles are
 * written to files and the HTTP request and response go through the HTTP package's SAPI factory and emitter.
 */

use GouveaTech\Core\Container\Container;
use GouveaTech\Core\Environment\Environment;
use GouveaTech\DataLayer\Connection;
use GouveaTech\DataLayer\ConnectionConfig;
use GouveaTech\Events\EventDispatcher;
use GouveaTech\Events\InstrumentedEventDispatcher;
use GouveaTech\Events\ListenerRegistry;
use GouveaTech\Http\Emitter\SapiResponseEmitter;
use GouveaTech\Http\Factory\ResponseFactory;
use GouveaTech\Http\Factory\SapiRequestFactory;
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
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7Server\ServerRequestCreator;
use Psr\Http\Message\ResponseInterface;

require dirname(__DIR__) . '/vendor/autoload.php';

final class BrowserOrderShipped
{
}

$storage = getenv('GT_PROFILER_BROWSER_STORAGE');
if (!is_string($storage) || $storage === '') {
    http_response_code(500);
    echo 'GT_PROFILER_BROWSER_STORAGE is required.';

    return true;
}

$http = new Psr17Factory();
$responses = new ResponseFactory($http, $http);
$container = new Container();
$container->instance('app.name', 'Browser fixture');
$container->alias('application.name', 'app.name');
$router = new Router($responses, new ControllerResolver($container));
$profiler = Profiler::fromEnvironment(Environment::fromProcess(), new ProfilerConfig($storage, maxProfiles: 20))
    ->withContainer($container)->withRouter($router)
    ->withSession(SessionInspector::fromKeys(static fn (): array => ['user_id', 'csrf_token', 'locale']));

$connection = Connection::connect(ConnectionConfig::sqlite(':memory:', PdoProfiling::options($profiler)));
$connection->executeStatement('CREATE TABLE products (id INTEGER PRIMARY KEY, name TEXT, description TEXT, price_in_cents INTEGER, category TEXT)');
for ($i = 1; $i <= 6; ++$i) {
    $connection->executeStatement('INSERT INTO products (name, description, price_in_cents, category) VALUES (?, ?, ?, ?)', ['Produto ' . $i, 'Descrição fictícia', 1000 * $i, 'Categoria']);
}
$listeners = new ListenerRegistry();
$listeners->addListener(BrowserOrderShipped::class, static function (BrowserOrderShipped $event): void {
});
$events = new InstrumentedEventDispatcher(new EventDispatcher($listeners), new EventsInstrumentation($profiler));

$router->group('', static function (RouteGroup $group) use ($connection, $events, $responses): void {
    $group->get('/products', static function () use ($connection, $events, $responses): ResponseInterface {
        foreach ($connection->select('SELECT id FROM products ORDER BY id') as $row) {
            $connection->fetchOne(
                'SELECT products.id, products.name, products.description, products.price_in_cents, products.category FROM products WHERE products.id = ? AND products.category = ? ORDER BY products.name',
                [$row['id'], 'Categoria'],
            );
        }
        $connection->scalar("SELECT COUNT(*) FROM products WHERE name LIKE 'Produto%' AND price_in_cents > 500");
        $events->dispatch(new BrowserOrderShipped());

        return $responses->html('<!doctype html><html lang="en"><head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1"><title>Products</title></head>'
            . '<body><main><h1>Products</h1><p>Synthetic catalogue page.</p></main></body></html>');
    })->name('products.index');
    $group->get('/failure', static function (): ResponseInterface {
        throw new RuntimeException('Synthetic failure with password=browser-secret-123');
    })->name('failure');
}, [new RouteInfoMiddleware($profiler)]);

$pipeline = new MiddlewareQueue([new ProfilerMiddleware($profiler, $http), new ProfilerEndpoint($profiler, $http, $http)]);
$request = (new SapiRequestFactory(new ServerRequestCreator($http, $http, $http, $http)))->fromGlobals();
try {
    $response = $pipeline->handle($request, $router);
} catch (Throwable) {
    $response = $responses->html('<!doctype html><html lang="en"><head><title>Error</title></head><body><h1>Application error</h1></body></html>', 500);
}
(new SapiResponseEmitter())->emit($response, $request->getMethod());

return true;
