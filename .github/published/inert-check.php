<?php

declare(strict_types=1);

/*
 * Published-package check: with gouveatech/profiler installed from Packagist, every environment other than the
 * exact string "local" is inert (no storage, no header, no toolbar, pages fall through to the application), and in
 * local only the allowed direct peer is served. Synthetic data only.
 */

use GouveaTech\Core\Environment\Environment;
use GouveaTech\Profiler\Http\ProfilerEndpoint;
use GouveaTech\Profiler\Http\ProfilerMiddleware;
use GouveaTech\Profiler\Profiler;
use GouveaTech\Profiler\ProfilerConfig;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\ServerRequest;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

require getcwd() . '/vendor/autoload.php';

$http = new Psr17Factory();
$application = new class ($http) implements RequestHandlerInterface {
    public function __construct(private readonly Psr17Factory $http)
    {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $status = $request->getUri()->getPath() === '/' ? 200 : 404;

        return $this->http->createResponse($status)->withHeader('Content-Type', 'text/html')
            ->withBody($this->http->createStream('<!doctype html><html><body><p>application ' . $status . '</p></body></html>'));
    }
};

$checks = 0;
$fail = static function (string $message): never {
    fwrite(STDERR, $message . "\n");
    exit(1);
};
$base = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'gt-profiler-published-' . bin2hex(random_bytes(6));
$request = static fn (string $path, array $server, array $headers = []): ServerRequest
    => new ServerRequest('GET', $path, $headers, null, '1.1', $server + ['REQUEST_TIME_FLOAT' => microtime(true)]);
$loopback = ['REMOTE_ADDR' => '127.0.0.1'];

$environments = [
    'missing' => [],
    'production' => ['APP_ENV' => 'production'],
    'staging' => ['APP_ENV' => 'staging'],
    'empty' => ['APP_ENV' => ''],
    'upper case' => ['APP_ENV' => 'LOCAL'],
    'padded' => ['APP_ENV' => ' local'],
    'NUL suffix' => ['APP_ENV' => "local\0"],
    'other name' => ['app_env' => 'local'],
];
foreach ($environments as $label => $variables) {
    $storage = $base . DIRECTORY_SEPARATOR . md5($label);
    $profiler = Profiler::fromEnvironment(new Environment($variables), new ProfilerConfig($storage));
    $page = (new ProfilerMiddleware($profiler, $http))->process($request('/', $loopback), $application);
    $panel = (new ProfilerEndpoint($profiler, $http, $http))->process($request('/_profiler', $loopback), $application);
    $direct = (new ProfilerEndpoint($profiler, $http, $http))->process($request('/_profiler/' . str_repeat('a', 32), $loopback), $application);
    if ($profiler->isEnabled() || $profiler->store() !== null) {
        $fail("{$label}: the profiler is enabled.");
    }
    if ($page->hasHeader(ProfilerMiddleware::HEADER) || str_contains((string) $page->getBody(), 'gt-profiler-bar')) {
        $fail("{$label}: header or toolbar added.");
    }
    if ($panel->getStatusCode() !== 404 || (string) $panel->getBody() !== '<!doctype html><html><body><p>application 404</p></body></html>'
        || $direct->getStatusCode() !== 404) {
        $fail("{$label}: the profiler pages did not fall through to the application.");
    }
    if (file_exists($storage)) {
        $fail("{$label}: storage was created.");
    }
    $checks += 4;
}

$storage = $base . DIRECTORY_SEPARATOR . 'local';
$local = Profiler::fromEnvironment(new Environment(['APP_ENV' => 'local']), new ProfilerConfig($storage));
$denied = [
    'external client' => [['REMOTE_ADDR' => '203.0.113.7'], []],
    'loopback proxy with X-Forwarded-For' => [$loopback, ['X-Forwarded-For' => '203.0.113.7']],
    'loopback proxy with Forwarded' => [$loopback, ['Forwarded' => 'for=203.0.113.7']],
    'spoofed X-Real-IP' => [['REMOTE_ADDR' => '203.0.113.7'], ['X-Real-IP' => '127.0.0.1']],
];
foreach ($denied as $label => [$server, $headers]) {
    $page = (new ProfilerMiddleware($local, $http))->process($request('/', $server, $headers), $application);
    $panel = (new ProfilerEndpoint($local, $http, $http))->process($request('/_profiler', $server, $headers), $application);
    if ($local->allows($request('/', $server, $headers)) || $page->hasHeader(ProfilerMiddleware::HEADER) || $panel->getStatusCode() !== 404) {
        $fail("local, {$label}: access was not refused.");
    }
    $checks += 3;
}
if (file_exists($storage)) {
    $fail('local: refused clients created storage.');
}

$page = (new ProfilerMiddleware($local, $http))->process($request('/?sortorder=synthetic-secret-value&token=synthetic-token-value', $loopback), $application);
$id = $page->getHeaderLine(ProfilerMiddleware::HEADER);
$panel = (new ProfilerEndpoint($local, $http, $http))->process($request('/_profiler/' . $id, $loopback), $application);
if (preg_match('/^[a-f0-9]{32}$/', $id) !== 1 || !str_contains((string) $page->getBody(), 'gt-profiler-bar') || $panel->getStatusCode() !== 200
    || str_contains((string) $panel->getBody(), 'synthetic-secret-value') || str_contains((string) $panel->getBody(), 'synthetic-token-value')
    || !str_contains((string) $panel->getBody(), 'sortorder')) {
    $fail('local, allowed client: the profile was not recorded, served and redacted.');
}
$checks += 5;

$files = glob($storage . DIRECTORY_SEPARATOR . '*.json') ?: [];
if (count($files) !== 1 || str_contains((string) file_get_contents($files[0]), 'synthetic-secret-value') || str_contains((string) file_get_contents($files[0]), 'synthetic-token-value')) {
    $fail('local: the stored profile is missing or holds the query value.');
}
$checks += 2;
foreach (array_merge(glob($storage . DIRECTORY_SEPARATOR . '{,.}*', GLOB_BRACE) ?: [], [$storage]) as $path) {
    if (is_file($path)) {
        unlink($path);
    }
}
@rmdir($storage);
@rmdir($base);

fwrite(STDOUT, "Published inert check passed: {$checks} assertions; 8 non-local environments inert, 4 refused clients, allowed client profiled and redacted.\n");
