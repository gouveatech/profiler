<?php

declare(strict_types=1);

namespace GouveaTech\Profiler\Tests;

use GouveaTech\Profiler\Exception\ProfileStorageException;
use GouveaTech\Profiler\Http\ProfilerMiddleware;
use GouveaTech\Profiler\Profile\Profile;
use GouveaTech\Profiler\ProfilerConfig;
use GouveaTech\Profiler\Session\SessionInspector;
use GouveaTech\Profiler\Storage\InMemoryProfileStore;
use GouveaTech\Profiler\Storage\ProfileStoreInterface;
use Fiber;
use LogicException;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;
use stdClass;

final class LifecycleTest extends ProfilerTestCase
{
    public function testApplicationExceptionsAreRecordedAndRethrownUnchanged(): void
    {
        $store = new InMemoryProfileStore();
        $profiler = $this->profiler(store: $store);
        $original = new LogicException('Broken invariant', 17);
        try {
            (new ProfilerMiddleware($profiler, $this->http))->process($this->request(), $this->handler(static function () use ($original): ResponseInterface {
                throw $original;
            }));
            self::fail('The exception must be re-thrown.');
        } catch (LogicException $caught) {
            self::assertSame($original, $caught);
        }
        self::assertFalse($profiler->isRecording(), 'No recording may survive an exception.');
        $profile = $store->latest(1)[0] ?? null;
        self::assertNotNull($profile);
        self::assertSame(500, $profile->status);
        self::assertSame(LogicException::class, $profile->exceptions[0]['class'] ?? null);
        self::assertSame('Broken invariant', $profile->exceptions[0]['message']);
        self::assertSame(__FILE__, $profile->exceptions[0]['file']);
    }

    public function testStorageFailuresNeverReachTheApplication(): void
    {
        $failing = new class () implements ProfileStoreInterface {
            public function save(Profile $profile): void
            {
                throw new ProfileStorageException('disk full');
            }

            public function find(string $id): ?Profile
            {
                return null;
            }

            public function latest(int $limit = 50, bool $withDetails = true): array
            {
                return [];
            }
        };
        $profiler = $this->profiler(store: $failing);
        $response = (new ProfilerMiddleware($profiler, $this->http))->process($this->request(), $this->handler(fn (): ResponseInterface => $this->htmlResponse()));
        self::assertSame(200, $response->getStatusCode());
        self::assertFalse($response->hasHeader(ProfilerMiddleware::HEADER));
        self::assertStringNotContainsString('gt-profiler-bar', (string) $response->getBody());
        self::assertFalse($profiler->isRecording());
    }

    public function testAnOccupiedStoragePathOnlyDisablesStorage(): void
    {
        $path = $this->temporaryPath();
        file_put_contents($path, 'not a directory');
        try {
            $profiler = $this->profiler(config: new ProfilerConfig($path));
            $response = (new ProfilerMiddleware($profiler, $this->http))->process($this->request(), $this->handler(fn (): ResponseInterface => $this->http->createResponse(204)));
            self::assertSame(204, $response->getStatusCode());
            self::assertFalse($response->hasHeader(ProfilerMiddleware::HEADER));
            self::assertSame('not a directory', file_get_contents($path));
        } finally {
            unlink($path);
        }
    }

    public function testASymbolicLinkStorageDirectoryIsRefused(): void
    {
        $target = $this->temporaryPath();
        mkdir($target);
        $link = $this->temporaryPath();
        if (!@symlink($target, $link)) {
            // Windows without the symbolic-link privilege cannot create the fixture; the Ubuntu CI jobs run it.
            self::assertSame('Windows', PHP_OS_FAMILY, 'Symbolic links must be available outside Windows.');

            return;
        }
        try {
            $profiler = $this->profiler(config: new ProfilerConfig($link));
            $response = (new ProfilerMiddleware($profiler, $this->http))->process($this->request(), $this->handler(fn (): ResponseInterface => $this->http->createResponse(200)));
            self::assertFalse($response->hasHeader(ProfilerMiddleware::HEADER));
            self::assertSame([], self::filesIn($target), 'Nothing is written through the link.');
        } finally {
            PHP_OS_FAMILY === 'Windows' ? @rmdir($link) : @unlink($link);
        }
    }

    public function testAStoragePathBelowASymbolicLinkAncestorIsRefused(): void
    {
        $target = $this->temporaryPath();
        mkdir($target);
        $link = $this->temporaryPath();
        if (!@symlink($target, $link)) {
            self::assertSame('Windows', PHP_OS_FAMILY, 'Symbolic links must be available outside Windows.');

            return;
        }
        try {
            $profiler = $this->profiler(config: new ProfilerConfig($link . DIRECTORY_SEPARATOR . 'profiles'));
            $response = (new ProfilerMiddleware($profiler, $this->http))->process(
                $this->request('GET', '/through-link'),
                $this->handler(fn (): ResponseInterface => $this->http->createResponse(200)),
            );
            self::assertFalse($response->hasHeader(ProfilerMiddleware::HEADER));
            self::assertSame([], self::filesIn($target), 'No profile file or directory may be created through the ancestor link.');
        } finally {
            PHP_OS_FAMILY === 'Windows' ? @rmdir($link) : @unlink($link);
        }
    }

    public function testNothingLeaksBetweenRequests(): void
    {
        $store = new InMemoryProfileStore();
        $profiler = $this->profiler(store: $store);
        $middleware = new ProfilerMiddleware($profiler, $this->http);

        $profiler->recordQuery('SELECT outside_any_request', 1000, 0);
        $profiler->recordEvent(new stdClass(), 1000);
        $profiler->recordRoute('outside', ['x']);
        $profiler->recordException(new RuntimeException('outside'));
        self::assertNull($profiler->end(200), 'Nothing is recorded before a request starts.');

        $middleware->process($this->request('GET', '/first'), $this->handler(function () use ($profiler): ResponseInterface {
            $profiler->recordQuery('SELECT first_request', 1000, 0);
            $profiler->recordEvent(new stdClass(), 1000);
            $profiler->recordRoute('first', ['a']);

            return $this->http->createResponse(200);
        }));
        $middleware->process($this->request('GET', '/second'), $this->handler(fn (): ResponseInterface => $this->http->createResponse(200)));

        [$second, $first] = $store->latest(2);
        self::assertSame('/first', $first->path);
        self::assertSame(['SELECT first_request'], array_column($first->queries, 'sql'));
        self::assertSame('/second', $second->path);
        self::assertSame([], $second->queries);
        self::assertSame([], $second->events);
        self::assertFalse($second->routeMatched);
        self::assertNull($second->routeName);
        self::assertSame([], $second->exceptions);
        self::assertNotSame($first->id, $second->id);
    }

    public function testNestedRequestsDoNotReplaceTheOuterRecording(): void
    {
        $store = new InMemoryProfileStore();
        $profiler = $this->profiler(store: $store);
        $middleware = new ProfilerMiddleware($profiler, $this->http);
        $response = $middleware->process($this->request('GET', '/outer'), $this->handler(function () use ($middleware, $profiler): ResponseInterface {
            $inner = $middleware->process($this->request('GET', '/inner'), $this->handler(function () use ($profiler): ResponseInterface {
                $profiler->recordQuery('SELECT from_inner', 1000, 0);

                return $this->http->createResponse(202);
            }));
            self::assertFalse($inner->hasHeader(ProfilerMiddleware::HEADER));

            return $this->http->createResponse(200);
        }));
        self::assertTrue($response->hasHeader(ProfilerMiddleware::HEADER));
        self::assertCount(1, $store->latest());
        self::assertSame('/outer', $store->latest()[0]->path);
        self::assertSame(['SELECT from_inner'], array_column($store->latest()[0]->queries, 'sql'));
    }

    public function testConcurrentFibersKeepRequestContextsIndependent(): void
    {
        $store = new InMemoryProfileStore();
        /** @var array<int, list<string>> $sessionKeys */
        $sessionKeys = [];
        $profiler = $this->profiler(store: $store)->withSession(SessionInspector::fromKeys(static function () use (&$sessionKeys): array {
            $fiber = Fiber::getCurrent();

            return $fiber === null ? [] : ($sessionKeys[spl_object_id($fiber)] ?? []);
        }));
        $middleware = new ProfilerMiddleware($profiler, $this->http);
        $first = new Fiber(function () use ($middleware, $profiler): void {
            $middleware->process($this->request('GET', '/fiber-a'), $this->handler(function () use ($profiler): ResponseInterface {
                $profiler->recordQuery('SELECT id FROM table_a', 1000, 0);
                Fiber::suspend();
                $profiler->recordQuery('SELECT id FROM table_a WHERE active = 1', 1000, 0);

                return $this->http->createResponse(201);
            }));
        });
        $second = new Fiber(function () use ($middleware, $profiler): void {
            $middleware->process($this->request('GET', '/fiber-b'), $this->handler(function () use ($profiler): ResponseInterface {
                $profiler->recordQuery('SELECT id FROM table_b', 1000, 0);

                return $this->http->createResponse(202);
            }));
        });
        $sessionKeys[spl_object_id($first)] = ['tenant_alpha'];
        $sessionKeys[spl_object_id($second)] = ['tenant_beta'];

        $first->start();
        $second->start();
        $first->resume();

        $profiles = $store->latest(2);
        self::assertCount(2, $profiles, 'Each concurrently active Fiber receives a profile.');
        $byPath = [];
        $sessionsByPath = [];
        foreach ($profiles as $profile) {
            $byPath[$profile->path] = array_column($profile->queries, 'sql');
            $sessionsByPath[$profile->path] = $profile->session;
        }
        self::assertSame(['SELECT id FROM table_a', 'SELECT id FROM table_a WHERE active = ?'], $byPath['/fiber-a'] ?? null);
        self::assertSame(['SELECT id FROM table_b'], $byPath['/fiber-b'] ?? null);
        self::assertSame(['tenant_alpha'], $sessionsByPath['/fiber-a']['keys'] ?? null);
        self::assertSame(['tenant_beta'], $sessionsByPath['/fiber-b']['keys'] ?? null);
    }

    public function testProfilerPagesAreNotProfiled(): void
    {
        $store = new InMemoryProfileStore();
        $profiler = $this->profiler(store: $store);
        foreach (['/_profiler', '/_profiler/', '/_profiler/profiler.css'] as $path) {
            self::assertFalse($profiler->begin($this->request('GET', $path)), $path);
        }
        self::assertTrue($profiler->begin($this->request('GET', '/_profilerx')), 'Only the exact prefix belongs to the profiler.');
        $profiler->abandon();
        self::assertFalse($profiler->isRecording());
        self::assertSame([], $store->latest());
    }

    public function testRecordingLimitsBoundMemoryAndKeepExactTotals(): void
    {
        $store = new InMemoryProfileStore();
        $profiler = $this->profiler(store: $store, config: new ProfilerConfig($this->temporaryPath(), maxQueries: 5, maxEvents: 3));
        (new ProfilerMiddleware($profiler, $this->http))->process($this->request(), $this->handler(function () use ($profiler): ResponseInterface {
            for ($i = 0; $i < 12; ++$i) {
                $profiler->recordQuery('SELECT ' . $i, 1_000_000, 0);
                $profiler->recordEvent(new stdClass(), 1000);
            }
            for ($i = 0; $i < 9; ++$i) {
                $profiler->recordException(new RuntimeException('e' . $i));
            }

            return $this->http->createResponse(200);
        }));
        $profile = $store->latest(1)[0] ?? null;
        self::assertNotNull($profile);
        self::assertCount(5, $profile->queries);
        self::assertSame(12, $profile->queriesTotal);
        self::assertEqualsWithDelta(12.0, $profile->queriesMs, 0.001, 'Time of uncounted statements still adds up.');
        self::assertCount(3, $profile->events);
        self::assertSame(12, $profile->eventsTotal);
        self::assertCount(5, $profile->exceptions);
        self::assertTrue($profile->truncated);
    }

    public function testManyRequestsKeepMemoryBounded(): void
    {
        $store = new InMemoryProfileStore(5);
        $profiler = $this->profiler(store: $store, config: new ProfilerConfig($this->temporaryPath(), maxQueries: 50));
        $middleware = new ProfilerMiddleware($profiler, $this->http);
        $run = function (int $requests) use ($middleware, $profiler): void {
            for ($r = 0; $r < $requests; ++$r) {
                $middleware->process($this->request('GET', '/item/' . $r), $this->handler(function () use ($profiler): ResponseInterface {
                    for ($q = 0; $q < 200; ++$q) {
                        $profiler->recordQuery('SELECT * FROM items WHERE id = ' . $q . ' /* ' . str_repeat('x', 200) . ' */', 1000, 1);
                    }

                    return $this->http->createResponse(200);
                }));
            }
        };
        $run(20);
        gc_collect_cycles();
        $before = memory_get_usage();
        $run(200);
        gc_collect_cycles();
        $growth = memory_get_usage() - $before;
        self::assertCount(5, $store->latest(100));
        self::assertLessThan(512 * 1024, $growth, 'Memory must not grow with the number of requests.');
    }
}
