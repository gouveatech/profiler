<?php

declare(strict_types=1);

namespace GouveaTech\Profiler\Tests;

use Closure;
use FilesystemIterator;
use GouveaTech\Core\Environment\Environment;
use GouveaTech\Profiler\Profiler;
use GouveaTech\Profiler\ProfilerConfig;
use GouveaTech\Profiler\Storage\ProfileStoreInterface;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

abstract class ProfilerTestCase extends TestCase
{
    protected Psr17Factory $http;

    /** @var list<string> */
    private array $directories = [];

    protected function setUp(): void
    {
        $this->http = new Psr17Factory();
    }

    protected function tearDown(): void
    {
        foreach ($this->directories as $directory) {
            self::removeTree($directory);
        }
        $this->directories = [];
    }

    /** A unique, not yet created directory under the system temporary directory. */
    protected function temporaryPath(): string
    {
        $path = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'gt-profiler-test-' . bin2hex(random_bytes(8));
        $this->directories[] = $path;

        return $path;
    }

    /** @param array<string, string> $environment */
    protected function profiler(array $environment = ['APP_ENV' => 'local'], ?ProfileStoreInterface $store = null, ?ProfilerConfig $config = null): Profiler
    {
        return Profiler::fromEnvironment(new Environment($environment), $config ?? new ProfilerConfig($this->temporaryPath()), $store);
    }

    /** @param array<string, mixed> $server */
    protected function request(string $method = 'GET', string $uri = '/', array $server = ['REMOTE_ADDR' => '127.0.0.1']): ServerRequestInterface
    {
        return new ServerRequest($method, $uri, [], null, '1.1', $server);
    }

    /** @param Closure(ServerRequestInterface): ResponseInterface $callback */
    protected function handler(Closure $callback): RequestHandlerInterface
    {
        return new class ($callback) implements RequestHandlerInterface {
            public int $calls = 0;

            /** @param Closure(ServerRequestInterface): ResponseInterface $callback */
            public function __construct(private readonly Closure $callback)
            {
            }

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                ++$this->calls;

                return ($this->callback)($request);
            }
        };
    }

    protected function htmlResponse(string $body = '<!doctype html><html><head><title>App</title></head><body><p>Hello</p></body></html>', int $status = 200): ResponseInterface
    {
        return $this->http->createResponse($status)
            ->withHeader('Content-Type', 'text/html; charset=utf-8')
            ->withBody($this->http->createStream($body));
    }

    protected function notFoundHandler(): RequestHandlerInterface
    {
        return $this->handler(fn (): ResponseInterface => $this->http->createResponse(404)->withBody($this->http->createStream('application 404')));
    }

    /** @return list<string> */
    protected static function filesIn(string $directory): array
    {
        if (!is_dir($directory)) {
            return [];
        }
        $files = [];
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file instanceof SplFileInfo && $file->isFile()) {
                $files[] = $file->getPathname();
            }
        }
        sort($files);

        return $files;
    }

    /** @return list<string> */
    protected static function profileFilesIn(string $directory): array
    {
        return array_values(array_filter(self::filesIn($directory), static fn (string $path): bool => str_ends_with($path, '.json')));
    }

    private static function removeTree(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }
        $base = realpath(sys_get_temp_dir());
        $resolved = realpath($directory);
        if ($base === false || $resolved === false || dirname($resolved) !== $base || !str_starts_with(basename($resolved), 'gt-profiler-test-')) {
            return;
        }
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($resolved, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($iterator as $entry) {
            if (!$entry instanceof SplFileInfo) {
                continue;
            }
            if ($entry->isDir() && !$entry->isLink()) {
                rmdir($entry->getPathname());
            } else {
                unlink($entry->getPathname());
            }
        }
        rmdir($resolved);
    }
}
