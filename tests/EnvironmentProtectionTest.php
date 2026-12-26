<?php

declare(strict_types=1);

namespace GouveaTech\Profiler\Tests;

use GouveaTech\Core\Environment\Environment;
use GouveaTech\Profiler\Environment\EnvironmentGate;
use GouveaTech\Profiler\Exception\InvalidProfilerConfigurationException;
use GouveaTech\Profiler\Http\ProfilerEndpoint;
use GouveaTech\Profiler\Http\ProfilerMiddleware;
use GouveaTech\Profiler\Integration\Pdo\PdoProfiling;
use GouveaTech\Profiler\Profiler;
use GouveaTech\Profiler\ProfilerConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\ResponseInterface;

final class EnvironmentProtectionTest extends ProfilerTestCase
{
    public function testOnlyTheExactLocalEnvironmentEnablesTheProfiler(): void
    {
        self::assertTrue(EnvironmentGate::evaluate(new Environment(['APP_ENV' => 'local']))->enabled);
        self::assertTrue($this->profiler()->isEnabled());
    }

    /** @return iterable<string, array{array<string, string>}> */
    public static function blockedEnvironments(): iterable
    {
        yield 'missing' => [[]];
        yield 'empty' => [['APP_ENV' => '']];
        yield 'production' => [['APP_ENV' => 'production']];
        yield 'prod' => [['APP_ENV' => 'prod']];
        yield 'staging' => [['APP_ENV' => 'staging']];
        yield 'testing' => [['APP_ENV' => 'testing']];
        yield 'development' => [['APP_ENV' => 'development']];
        yield 'upper case' => [['APP_ENV' => 'LOCAL']];
        yield 'mixed case' => [['APP_ENV' => 'Local']];
        yield 'leading space' => [['APP_ENV' => ' local']];
        yield 'trailing space' => [['APP_ENV' => 'local ']];
        yield 'trailing newline' => [['APP_ENV' => "local\n"]];
        yield 'null byte' => [['APP_ENV' => "local\0"]];
        yield 'prefix' => [['APP_ENV' => 'local-production']];
        yield 'wrong variable' => [['ENV' => 'local']];
        yield 'request header variable' => [['HTTP_APP_ENV' => 'local']];
        yield 'lower-case variable' => [['app_env' => 'local']];
    }

    /** @param array<string, string> $environment */
    #[DataProvider('blockedEnvironments')]
    public function testAnyOtherEnvironmentKeepsEveryEntryPointClosed(array $environment): void
    {
        $storage = $this->temporaryPath();
        $profiler = Profiler::fromEnvironment(new Environment($environment), new ProfilerConfig($storage));
        self::assertFalse(EnvironmentGate::evaluate(new Environment($environment))->enabled);
        self::assertFalse($profiler->isEnabled());
        self::assertNull($profiler->store());
        self::assertSame([], PdoProfiling::options($profiler));

        $request = $this->request();
        self::assertFalse($profiler->allows($request));
        self::assertFalse($profiler->begin($request));
        $profiler->recordQuery('SELECT 1', 1000, 0);
        self::assertNull($profiler->end(200));

        $response = $this->htmlResponse();
        $handler = $this->handler(static fn (): ResponseInterface => $response);
        $result = (new ProfilerMiddleware($profiler, $this->http))->process($request, $handler);
        self::assertSame($response, $result, 'A disabled profiler must return the application response untouched.');
        self::assertFalse($result->hasHeader(ProfilerMiddleware::HEADER));

        $endpoint = new ProfilerEndpoint($profiler, $this->http, $this->http);
        foreach (['/_profiler', '/_profiler/', '/_profiler/profiler.css', '/_profiler/' . str_repeat('a', 32), '/_profiler/../etc'] as $path) {
            $fallback = $this->notFoundHandler();
            $answer = $endpoint->process($this->request('GET', $path), $fallback);
            self::assertSame(404, $answer->getStatusCode());
            self::assertSame('application 404', (string) $answer->getBody(), 'The pages must not exist outside local: ' . $path);
            self::assertFalse($answer->hasHeader('X-Robots-Tag'));
        }
        self::assertDirectoryDoesNotExist($storage, 'A disabled profiler must not create its storage directory.');
    }

    public function testProcessEnvironmentIgnoresRequestHeaderVariables(): void
    {
        $previous = getenv('APP_ENV');
        putenv('APP_ENV');
        putenv('HTTP_APP_ENV=local');
        $_ENV['HTTP_APP_ENV'] = 'local';
        try {
            self::assertFalse(EnvironmentGate::evaluate(Environment::fromProcess())->enabled);
        } finally {
            putenv('HTTP_APP_ENV');
            unset($_ENV['HTTP_APP_ENV']);
            if (is_string($previous)) {
                putenv('APP_ENV=' . $previous);
            }
        }
    }

    public function testOnlyAllowedClientAddressesAreProfiledOrServed(): void
    {
        $profiler = $this->profiler();
        self::assertTrue($profiler->allows($this->request()));
        self::assertTrue($profiler->allows($this->request('GET', '/', ['REMOTE_ADDR' => '::1'])));
        self::assertTrue($profiler->allows($this->request('GET', '/', ['REMOTE_ADDR' => '0:0:0:0:0:0:0:1'])), 'IPv6 forms are normalised.');
        foreach (['Forwarded', 'X-Forwarded-For', 'X-Real-IP', 'X-Client-IP', 'CF-Connecting-IP', 'True-Client-IP'] as $header) {
            self::assertFalse($profiler->allows($this->request()->withHeader($header, '198.51.100.7')), $header);
        }

        $denied = [
            'remote address' => ['REMOTE_ADDR' => '203.0.113.7'],
            'private network' => ['REMOTE_ADDR' => '10.0.0.5'],
            'missing address' => [],
            'not an address' => ['REMOTE_ADDR' => 'localhost'],
            'array address' => ['REMOTE_ADDR' => ['127.0.0.1']],
            'address with port' => ['REMOTE_ADDR' => '127.0.0.1:8080'],
            'forwarded header cannot permit a remote peer' => ['REMOTE_ADDR' => '203.0.113.7', 'HTTP_X_FORWARDED_FOR' => '127.0.0.1', 'HTTP_X_REAL_IP' => '127.0.0.1'],
        ];
        $endpoint = new ProfilerEndpoint($profiler, $this->http, $this->http);
        foreach ($denied as $case => $server) {
            $request = $this->request('GET', '/_profiler', $server)->withHeader('X-Forwarded-For', '127.0.0.1');
            self::assertFalse($profiler->allows($request), $case);
            self::assertFalse($profiler->begin($request), $case);
            self::assertSame('application 404', (string) $endpoint->process($request, $this->notFoundHandler())->getBody(), $case);
        }
    }

    public function testAConfiguredClientAddressIsHonoured(): void
    {
        $profiler = $this->profiler(config: new ProfilerConfig($this->temporaryPath(), allowedClientIps: ['172.17.0.1']));
        self::assertTrue($profiler->allows($this->request('GET', '/', ['REMOTE_ADDR' => '172.17.0.1'])));
        self::assertFalse($profiler->allows($this->request()), 'Loopback is not implied once the list is configured.');
    }

    /** @return iterable<string, array{\Closure(string): ProfilerConfig}> */
    public static function invalidConfigurations(): iterable
    {
        yield 'empty storage path' => [static fn (string $path): ProfilerConfig => new ProfilerConfig('')];
        yield 'relative storage path' => [static fn (string $path): ProfilerConfig => new ProfilerConfig('var/profiler')];
        yield 'null byte in path' => [static fn (string $path): ProfilerConfig => new ProfilerConfig($path . "\0x")];
        yield 'parent segment' => [static fn (string $path): ProfilerConfig => new ProfilerConfig($path . '/../etc')];
        yield 'stream wrapper' => [static fn (string $path): ProfilerConfig => new ProfilerConfig('phar:///tmp/x.phar')];
        yield 'root prefix' => [static fn (string $path): ProfilerConfig => new ProfilerConfig($path, routePrefix: '/')];
        yield 'relative prefix' => [static fn (string $path): ProfilerConfig => new ProfilerConfig($path, routePrefix: '_profiler')];
        yield 'upper-case prefix' => [static fn (string $path): ProfilerConfig => new ProfilerConfig($path, routePrefix: '/Profiler')];
        yield 'traversal prefix' => [static fn (string $path): ProfilerConfig => new ProfilerConfig($path, routePrefix: '/a/../b')];
        yield 'prefix with space' => [static fn (string $path): ProfilerConfig => new ProfilerConfig($path, routePrefix: '/a b')];
        yield 'no allowed address' => [static fn (string $path): ProfilerConfig => new ProfilerConfig($path, allowedClientIps: [])];
        yield 'host name address' => [static fn (string $path): ProfilerConfig => new ProfilerConfig($path, allowedClientIps: ['localhost'])];
        yield 'cidr address' => [static fn (string $path): ProfilerConfig => new ProfilerConfig($path, allowedClientIps: ['10.0.0.0/8'])];
        yield 'non-string address' => [static fn (string $path): ProfilerConfig => new ProfilerConfig($path, allowedClientIps: [127])];
        yield 'zero profiles' => [static fn (string $path): ProfilerConfig => new ProfilerConfig($path, maxProfiles: 0)];
        yield 'too many queries' => [static fn (string $path): ProfilerConfig => new ProfilerConfig($path, maxQueries: 10_001)];
        yield 'zero events' => [static fn (string $path): ProfilerConfig => new ProfilerConfig($path, maxEvents: 0)];
        yield 'tiny profile size' => [static fn (string $path): ProfilerConfig => new ProfilerConfig($path, maxProfileBytes: 100)];
        yield 'huge toolbar body' => [static fn (string $path): ProfilerConfig => new ProfilerConfig($path, maxToolbarBodyBytes: PHP_INT_MAX)];
    }

    /** @param \Closure(string): ProfilerConfig $factory */
    #[DataProvider('invalidConfigurations')]
    public function testInvalidConfigurationIsRejected(\Closure $factory): void
    {
        $this->expectException(InvalidProfilerConfigurationException::class);
        $factory($this->temporaryPath());
    }

    public function testValidConfigurationIsNormalised(): void
    {
        $config = new ProfilerConfig($this->temporaryPath(), routePrefix: '/dev/profiler', allowedClientIps: ['127.0.0.1', '::0001', '127.0.0.1']);
        self::assertSame('/dev/profiler', $config->routePrefix);
        self::assertSame(['127.0.0.1', '::1'], $config->allowedClientIps);
    }
}
