<?php

declare(strict_types=1);

/*
 * Runtime check after `composer install --no-dev`: the profiler works with its required packages only
 * (no DataLayer, no Events, no PHPUnit), under both the standard and the authoritative autoloader.
 */

use GouveaTech\Core\Container\Container;
use GouveaTech\Core\Environment\Environment;
use GouveaTech\Profiler\Http\ProfilerEndpoint;
use GouveaTech\Profiler\Http\ProfilerMiddleware;
use GouveaTech\Profiler\Profiler;
use GouveaTech\Profiler\ProfilerConfig;
use GouveaTech\Profiler\Storage\InMemoryProfileStore;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\ServerRequest;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

require dirname(__DIR__) . '/vendor/autoload.php';

foreach (['GouveaTech\\DataLayer\\Connection', 'GouveaTech\\Events\\EventDispatcher', 'PHPUnit\\Framework\\TestCase'] as $absent) {
    if (class_exists($absent)) {
        fwrite(STDERR, "{$absent} must not be installed for the minimal runtime check.\n");
        exit(1);
    }
}

$http = new Psr17Factory();
$application = new class ($http) implements RequestHandlerInterface {
    public function __construct(private readonly Psr17Factory $http)
    {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        return $this->http->createResponse(200)->withHeader('Content-Type', 'text/html')
            ->withBody($this->http->createStream('<!doctype html><html><body><p>ok</p></body></html>'));
    }
};
$server = ['REMOTE_ADDR' => '127.0.0.1', 'REQUEST_TIME_FLOAT' => microtime(true)];

$profiler = Profiler::fromEnvironment(new Environment(['APP_ENV' => 'local']), new ProfilerConfig(sys_get_temp_dir() . '/gt-profiler-minimal'), new InMemoryProfileStore())
    ->withContainer(new Container());
$response = (new ProfilerMiddleware($profiler, $http))->process(new ServerRequest('GET', '/', [], null, '1.1', $server), $application);
$id = $response->getHeaderLine(ProfilerMiddleware::HEADER);
$page = (new ProfilerEndpoint($profiler, $http, $http))->process(new ServerRequest('GET', '/_profiler/' . $id, [], null, '1.1', $server), $application);
if (!str_contains((string) $response->getBody(), 'gt-profiler-bar') || $page->getStatusCode() !== 200 || !str_contains((string) $page->getBody(), 'Container')) {
    fwrite(STDERR, "The local profiler did not work with the required packages only.\n");
    exit(1);
}

$disabled = Profiler::fromEnvironment(new Environment([]), new ProfilerConfig(sys_get_temp_dir() . '/gt-profiler-minimal'));
$plain = (new ProfilerMiddleware($disabled, $http))->process(new ServerRequest('GET', '/', [], null, '1.1', $server), $application);
if ($plain->hasHeader(ProfilerMiddleware::HEADER) || is_dir(sys_get_temp_dir() . '/gt-profiler-minimal')) {
    fwrite(STDERR, "The disabled profiler left a trace.\n");
    exit(1);
}

fwrite(STDOUT, "Minimal runtime check passed: profile {$id} recorded and served; disabled profiler inert.\n");
