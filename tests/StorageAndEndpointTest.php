<?php

declare(strict_types=1);

namespace GouveaTech\Profiler\Tests;

use GouveaTech\Profiler\Exception\ProfileStorageException;
use GouveaTech\Profiler\Http\ProfilerEndpoint;
use GouveaTech\Profiler\Http\ProfilerMiddleware;
use GouveaTech\Profiler\Profile\Profile;
use GouveaTech\Profiler\ProfilerConfig;
use GouveaTech\Profiler\Storage\FileProfileStore;
use GouveaTech\Profiler\Storage\InMemoryProfileStore;
use Psr\Http\Message\ResponseInterface;

final class StorageAndEndpointTest extends ProfilerTestCase
{
    public function testFilesAreCreatedLazilyRoundTripAndArePruned(): void
    {
        $path = $this->temporaryPath();
        $profiler = $this->profiler(config: new ProfilerConfig($path, maxProfiles: 3));
        self::assertDirectoryDoesNotExist($path, 'Creating an enabled profiler writes nothing.');
        $middleware = new ProfilerMiddleware($profiler, $this->http);
        $ids = [];
        for ($i = 0; $i < 5; ++$i) {
            $ids[] = $middleware->process($this->request('GET', '/page/' . $i), $this->handler(fn (): ResponseInterface => $this->http->createResponse(200)))
                ->getHeaderLine(ProfilerMiddleware::HEADER);
            usleep(2000);
        }
        $files = self::profileFilesIn($path);
        self::assertCount(3, $files);
        foreach ($files as $file) {
            self::assertMatchesRegularExpression('/\d{20}-[a-f0-9]{32}\.json\z/', $file);
        }
        $store = $profiler->store();
        self::assertNotNull($store);
        self::assertNull($store->find($ids[0]), 'The oldest profiles are removed first.');
        self::assertNull($store->find($ids[1]));
        $latest = $store->latest();
        self::assertSame([$ids[4], $ids[3], $ids[2]], array_map(static fn (Profile $profile): string => $profile->id, $latest));
        $found = $store->find($ids[4]);
        self::assertNotNull($found);
        self::assertEquals($latest[0]->toArray(), $found->toArray());
        self::assertSame('/page/4', $found->path);
    }

    public function testLookupsCannotLeaveTheDirectoryAndCorruptFilesAreIgnored(): void
    {
        $path = $this->temporaryPath();
        $store = new FileProfileStore($path);
        mkdir($path, 0700);
        $id = str_repeat('ab', 16);
        foreach (['../etc/passwd', '..\\..\\boot.ini', strtoupper($id), substr($id, 1), $id . 'a', '', "{$id}\0"] as $lookup) {
            self::assertNull($store->find($lookup), var_export($lookup, true));
        }
        file_put_contents($path . '/00000000000000000001-' . $id . '.json', '{not json');
        file_put_contents($path . '/00000000000000000002-' . str_repeat('cd', 16) . '.json', '{"schema":99}');
        file_put_contents($path . '/00000000000000000003-' . str_repeat('ef', 16) . '.json', json_encode(['schema' => 1, 'id' => '../x']));
        file_put_contents($path . '/notes.json', '{}');
        self::assertNull($store->find($id));
        self::assertNull($store->find(str_repeat('cd', 16)));
        self::assertSame([], $store->latest());
    }

    public function testOversizedFilesAreNotRead(): void
    {
        $path = $this->temporaryPath();
        $profiler = $this->profiler(config: new ProfilerConfig($path));
        $id = (new ProfilerMiddleware($profiler, $this->http))->process($this->request(), $this->handler(fn (): ResponseInterface => $this->http->createResponse(200)))
            ->getHeaderLine(ProfilerMiddleware::HEADER);
        $files = self::profileFilesIn($path);
        self::assertCount(1, $files);
        $contents = (string) file_get_contents($files[0]);
        file_put_contents($files[0], $contents . str_repeat(' ', 20_000));
        $small = new FileProfileStore($path, 50, 16_384);
        self::assertNull($small->find($id), 'A file above the size limit is ignored, not parsed.');
        self::assertNotNull((new FileProfileStore($path))->find($id));
    }

    public function testProfilesAboveTheSizeLimitAreCompacted(): void
    {
        $path = $this->temporaryPath();
        $profiler = $this->profiler(config: new ProfilerConfig($path, maxQueries: 5000, maxProfileBytes: 16_384));
        $id = (new ProfilerMiddleware($profiler, $this->http))->process($this->request(), $this->handler(function () use ($profiler): ResponseInterface {
            for ($i = 0; $i < 2000; ++$i) {
                $profiler->recordQuery('SELECT column_' . $i . ' FROM table_' . $i, 1000, 0);
            }

            return $this->http->createResponse(200);
        }))->getHeaderLine(ProfilerMiddleware::HEADER);
        $files = self::profileFilesIn($path);
        self::assertCount(1, $files);
        self::assertLessThanOrEqual(16_384, filesize($files[0]));
        $profile = $profiler->store()?->find($id);
        self::assertNotNull($profile);
        self::assertTrue($profile->truncated);
        self::assertSame(2000, $profile->queriesTotal);
        self::assertLessThan(2000, count($profile->queries));
    }

    public function testListingsLoadProfilesWithoutTheirDetails(): void
    {
        $path = $this->temporaryPath();
        $memory = new InMemoryProfileStore();
        foreach ([$this->profiler(config: new ProfilerConfig($path)), $this->profiler(store: $memory)] as $profiler) {
            (new ProfilerMiddleware($profiler, $this->http))->process($this->request(), $this->handler(function () use ($profiler): ResponseInterface {
                for ($i = 0; $i < 40; ++$i) {
                    $profiler->recordQuery('SELECT ' . $i, 1000, 0);
                    $profiler->recordEvent(new \stdClass(), 1000);
                }

                return $this->http->createResponse(200);
            }));
            $store = $profiler->store();
            self::assertNotNull($store);
            $full = $store->latest(1)[0];
            $summary = $store->latest(1, false)[0];
            self::assertCount(40, $full->queries);
            self::assertSame([], $summary->queries);
            self::assertSame([], $summary->events);
            self::assertSame(40, $summary->queriesTotal, 'Totals stay exact in a listing.');
            self::assertSame(40, $summary->eventsTotal);
            self::assertSame($full->id, $summary->id);
            self::assertCount(40, $store->find($full->id)->queries ?? [], 'The profile page still gets every detail.');
        }
    }

    public function testStoreRejectsUnsafeSettings(): void
    {
        foreach ([
            fn () => new FileProfileStore(''),
            fn () => new FileProfileStore("/tmp/a\0b"),
            fn () => new FileProfileStore('relative/path'),
            fn () => new FileProfileStore('/tmp/../outside'),
            fn () => new FileProfileStore('php://temp'),
            fn () => new FileProfileStore('/tmp/x', 0),
            fn () => new FileProfileStore('/tmp/x', 50, 10),
        ] as $factory) {
            try {
                $factory();
                self::fail('Unsafe store settings must be rejected.');
            } catch (ProfileStorageException) {
                self::addToAssertionCount(1);
            }
        }
        $this->expectException(\InvalidArgumentException::class);
        new InMemoryProfileStore(0);
    }

    public function testStoredProfileFilesHavePrivatePosixModeEvenInAnExistingDirectory(): void
    {
        $path = $this->temporaryPath();
        if (PHP_OS_FAMILY === 'Windows') {
            mkdir($path, 0700);
            $profiler = $this->profiler(config: new ProfilerConfig($path));
            (new ProfilerMiddleware($profiler, $this->http))->process($this->request(), $this->handler(fn (): ResponseInterface => $this->http->createResponse(200)));
            self::assertCount(1, self::profileFilesIn($path));

            return;
        }

        $previousMask = umask(0022);
        try {
            mkdir($path, 0700);
            $profiler = $this->profiler(config: new ProfilerConfig($path));
            (new ProfilerMiddleware($profiler, $this->http))->process($this->request(), $this->handler(fn (): ResponseInterface => $this->http->createResponse(200)));
        } finally {
            umask($previousMask);
        }
        $files = self::profileFilesIn($path);
        self::assertCount(1, $files);
        self::assertSame(0600, fileperms($files[0]) & 0777, 'Stored diagnostic data must not be readable by other local users.');
    }

    public function testStorageDirectoryPermissionsFailClosedOnPosixAndDeferToNtfsOnWindows(): void
    {
        $path = $this->temporaryPath();
        $memory = new InMemoryProfileStore();
        $profiler = $this->profiler(store: $memory);
        (new ProfilerMiddleware($profiler, $this->http))->process($this->request(), $this->handler(fn (): ResponseInterface => $this->http->createResponse(200)));
        $profile = $memory->latest(1)[0] ?? null;
        self::assertNotNull($profile);

        if (PHP_OS_FAMILY === 'Windows') {
            mkdir($path, 0700);
            $store = new FileProfileStore($path);
            $store->save($profile);
            self::assertNotNull($store->find($profile->id), 'Windows relies on the parent NTFS ACL.');

            return;
        }

        $previousMask = umask(0);
        try {
            mkdir($path, 0755);
        } finally {
            umask($previousMask);
        }
        self::assertSame(0755, fileperms($path) & 0777);

        $store = new FileProfileStore($path);
        self::assertSame([], $store->latest(), 'Reads fail closed when directory names are visible to other local users.');
        try {
            $store->save($profile);
            self::fail('A pre-existing storage directory with broad permissions must not receive profiles.');
        } catch (ProfileStorageException) {
            self::addToAssertionCount(1);
        }
        self::assertSame([], self::filesIn($path));
    }

    public function testConcurrentWritersWaitForTheStoreLock(): void
    {
        $path = $this->temporaryPath();
        mkdir($path, 0700);
        $lockPath = $path . DIRECTORY_SEPARATOR . '.profiler.lock';
        $lock = fopen($lockPath, 'c+b');
        self::assertIsResource($lock);
        self::assertTrue(flock($lock, LOCK_EX));

        $workerPath = $path . DIRECTORY_SEPARATOR . 'writer.php';
        $readyPath = $path . DIRECTORY_SEPARATOR . 'writer.ready';
        $workerSource = <<<'PHP'
            <?php
            declare(strict_types=1);

            require $argv[1];

            file_put_contents($argv[2], 'ready');
            $profile = new \GouveaTech\Profiler\Profile\Profile(
                id: $argv[4], createdAt: gmdate(DATE_ATOM), method: 'GET', path: '/concurrent', queryKeys: [],
                status: 200, contentType: 'text/html', bootMs: null, appMs: 0.1, totalMs: 0.1,
                peakMemoryBytes: memory_get_peak_usage(true), routeName: null, routeParameters: [], routeMatched: false,
                routes: [], routesTotal: 0, container: null, queries: [], queriesTotal: 0, queriesMs: 0.0,
                repeatedQueries: [], events: [], eventsTotal: 0, session: null, exceptions: [], truncated: false,
            );
            (new \GouveaTech\Profiler\Storage\FileProfileStore($argv[3], maxProfiles: 1))->save($profile);
            PHP;
        file_put_contents($workerPath, $workerSource);

        $process = null;
        try {
            $process = proc_open([PHP_BINARY, $workerPath, dirname(__DIR__) . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'autoload.php', $readyPath, $path, str_repeat('a', 32)], [
                0 => ['pipe', 'r'],
                1 => ['file', $path . DIRECTORY_SEPARATOR . 'writer.out', 'wb'],
                2 => ['file', $path . DIRECTORY_SEPARATOR . 'writer.err', 'wb'],
            ], $pipes, dirname(__DIR__));
            if (!is_resource($process)) {
                self::fail('A PHP worker process could not be started.');
            }
            fclose($pipes[0]);

            $deadline = hrtime(true) + 10_000_000_000;
            while (!is_file($readyPath) && hrtime(true) < $deadline) {
                usleep(1000);
            }
            self::assertFileExists($readyPath, 'The child writer must be ready before checking the lock.');
            self::assertTrue(proc_get_status($process)['running'], 'A second process must wait while another writer holds the store lock.');

            flock($lock, LOCK_UN);
            fclose($lock);
            $exitCode = proc_close($process);
            $process = null;
            self::assertSame(0, $exitCode);
            self::assertNotNull((new FileProfileStore($path))->find(str_repeat('a', 32)));
        } finally {
            if (is_resource($lock)) {
                flock($lock, LOCK_UN);
                fclose($lock);
            }
            if (is_resource($process)) {
                proc_terminate($process);
                proc_close($process);
            }
        }
    }

    public function testAnOverfullDirectoryIsBoundedAndRejectsNewWrites(): void
    {
        $path = $this->temporaryPath();
        mkdir($path, 0700);
        for ($index = 0; $index < 65; ++$index) {
            file_put_contents($path . DIRECTORY_SEPARATOR . 'unrelated-' . $index . '.txt', 'x');
        }
        $memory = new InMemoryProfileStore();
        $profiler = $this->profiler(store: $memory);
        (new ProfilerMiddleware($profiler, $this->http))->process($this->request(), $this->handler(fn (): ResponseInterface => $this->http->createResponse(200)));
        $profile = $memory->latest(1)[0] ?? null;
        self::assertNotNull($profile);

        $store = new FileProfileStore($path, maxProfiles: 1);
        self::assertSame([], $store->latest(), 'An overfull directory does not allocate a full scan result.');
        try {
            $store->save($profile);
            self::fail('A write must stop when the storage directory exceeds its entry budget.');
        } catch (ProfileStorageException) {
            self::addToAssertionCount(1);
        }
        self::assertSame([], array_values(array_filter(scandir($path) ?: [], static fn (string $name): bool => str_ends_with($name, '.json'))));
    }

    public function testAnOversizedStoredListIsRejectedBeforeCopyingItsRows(): void
    {
        $path = $this->temporaryPath();
        mkdir($path, 0700);
        $memory = new InMemoryProfileStore();
        $profiler = $this->profiler(store: $memory);
        (new ProfilerMiddleware($profiler, $this->http))->process($this->request(), $this->handler(fn (): ResponseInterface => $this->http->createResponse(200)));
        $profile = $memory->latest(1)[0] ?? null;
        self::assertNotNull($profile);
        $base = json_encode($profile->toArray(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
        $event = '{"event":"x","ms":1.0}';
        $events = str_repeat($event . ',', 10_000) . $event;
        $hostile = str_replace('"events":[],"events_total":0', '"events":[' . $events . '],"events_total":10001', $base);
        self::assertNotSame($base, $hostile);
        $name = sprintf('%020d-%s.json', (int) floor(microtime(true) * 1_000_000), $profile->id);
        file_put_contents($path . DIRECTORY_SEPARATOR . $name, $hostile);

        self::assertNull((new FileProfileStore($path))->find($profile->id));
    }

    public function testTamperedStoredProfilesAreRedactedAgainWhenRead(): void
    {
        $path = $this->temporaryPath();
        mkdir($path, 0700);
        $memory = new InMemoryProfileStore();
        $profiler = $this->profiler(store: $memory);
        (new ProfilerMiddleware($profiler, $this->http))->process($this->request(), $this->handler(fn (): ResponseInterface => $this->http->createResponse(200)));
        $profile = $memory->latest(1)[0] ?? null;
        self::assertNotNull($profile);
        $data = $profile->toArray();
        $request = $data['request'] ?? null;
        self::assertIsArray($request);
        $request['content_type'] = 'application/json; password=stored-file-secret-883';
        $request['query_keys'] = ['password'];
        $data['request'] = $request;
        $data['exceptions'] = [[
            'class' => \RuntimeException::class,
            'message' => 'password=stored-file-secret-883',
            'file' => '/tmp/exception.php',
            'line' => 1,
        ]];
        $name = sprintf('%020d-%s.json', (int) floor(microtime(true) * 1_000_000), $profile->id);
        file_put_contents($path . DIRECTORY_SEPARATOR . $name, json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));

        $loaded = (new FileProfileStore($path))->find($profile->id);
        self::assertNotNull($loaded);
        self::assertSame('application/json', $loaded->contentType);
        self::assertSame(['[REDACTED]'], $loaded->queryKeys);
        $rendered = json_encode($loaded->toArray(), JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString('stored-file-secret-883', $rendered);
    }

    public function testPagesListShowAndStyleProfilesWithSecurityHeaders(): void
    {
        $profiler = $this->profiler(store: new InMemoryProfileStore());
        $id = (new ProfilerMiddleware($profiler, $this->http))->process($this->request('POST', '/orders'), $this->handler(fn (): ResponseInterface => $this->http->createResponse(201)))
            ->getHeaderLine(ProfilerMiddleware::HEADER);
        $endpoint = new ProfilerEndpoint($profiler, $this->http, $this->http);
        $fallback = $this->notFoundHandler();

        $index = $endpoint->process($this->request('GET', '/_profiler'), $fallback);
        self::assertSame(200, $index->getStatusCode());
        self::assertStringContainsString('href="/_profiler/' . $id . '"', (string) $index->getBody());
        self::assertStringContainsString('POST /orders', (string) $index->getBody());

        $detail = $endpoint->process($this->request('GET', '/_profiler/' . $id), $fallback);
        self::assertSame(200, $detail->getStatusCode());
        $html = (string) $detail->getBody();
        self::assertStringContainsString('<h1><span class="gt-prof-method">POST</span> <span class="gt-prof-path">/orders</span></h1>', $html);
        self::assertStringNotContainsString('<script', $html);
        self::assertStringNotContainsString('style=', $html, 'No inline style: the pages work under a strict CSP.');
        self::assertSame((string) strlen($html), $detail->getHeaderLine('Content-Length'));

        $css = $endpoint->process($this->request('GET', '/_profiler/profiler.css'), $fallback);
        self::assertSame('text/css; charset=utf-8', $css->getHeaderLine('Content-Type'));
        self::assertStringContainsString('.gt-profiler-bar', (string) $css->getBody());

        foreach ([$index, $detail, $css] as $response) {
            self::assertSame('no-store', $response->getHeaderLine('Cache-Control'));
            self::assertSame('nosniff', $response->getHeaderLine('X-Content-Type-Options'));
            self::assertSame('DENY', $response->getHeaderLine('X-Frame-Options'));
            self::assertSame('noindex, nofollow', $response->getHeaderLine('X-Robots-Tag'));
            self::assertStringContainsString("script-src 'none'", $response->getHeaderLine('Content-Security-Policy'));
            self::assertStringContainsString("frame-ancestors 'none'", $response->getHeaderLine('Content-Security-Policy'));
        }

        $head = $endpoint->process($this->request('HEAD', '/_profiler/' . $id), $fallback);
        self::assertSame(200, $head->getStatusCode());
        self::assertSame('', (string) $head->getBody());

        $missing = $endpoint->process($this->request('GET', '/_profiler/' . str_repeat('0', 32)), $fallback);
        self::assertSame(404, $missing->getStatusCode());
        self::assertStringContainsString('Profile not found', (string) $missing->getBody());
        foreach (['/_profiler/not-an-id', '/_profiler/' . $id . '/extra', '/_profiler/%2e%2e%2fcomposer.json', '/_profiler/' . strtoupper($id)] as $path) {
            self::assertSame(404, $endpoint->process($this->request('GET', $path), $fallback)->getStatusCode(), $path);
        }
    }

    public function testPagesAcceptNoStateChangingMethodsAndIgnoreQueryParameters(): void
    {
        $profiler = $this->profiler(store: new InMemoryProfileStore());
        $endpoint = new ProfilerEndpoint($profiler, $this->http, $this->http);
        foreach (['POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'] as $method) {
            $handler = $this->notFoundHandler();
            $response = $endpoint->process($this->request($method, '/_profiler'), $handler);
            self::assertSame('application 404', (string) $response->getBody(), $method);
        }
        $plain = (string) $endpoint->process($this->request('GET', '/_profiler'), $this->notFoundHandler())->getBody();
        $withQuery = (string) $endpoint->process(
            $this->request('GET', '/_profiler?eval=phpinfo()&file=../../composer.json&id=1')->withQueryParams(['eval' => 'phpinfo()', 'file' => '../../composer.json']),
            $this->notFoundHandler(),
        )->getBody();
        self::assertSame($plain, $withQuery);
    }

    public function testOtherPathsPassThroughToTheApplication(): void
    {
        $profiler = $this->profiler(store: new InMemoryProfileStore());
        $endpoint = new ProfilerEndpoint($profiler, $this->http, $this->http);
        foreach (['/', '/profiler', '/_profilerx', '/app/_profiler'] as $path) {
            self::assertSame('application 404', (string) $endpoint->process($this->request('GET', $path), $this->notFoundHandler())->getBody(), $path);
        }
    }

    public function testACustomPrefixMovesTheToolbarLinkAndThePages(): void
    {
        $profiler = $this->profiler(store: new InMemoryProfileStore(), config: new ProfilerConfig($this->temporaryPath(), routePrefix: '/dev/profiler'));
        $response = (new ProfilerMiddleware($profiler, $this->http))->process($this->request(), $this->handler(fn (): ResponseInterface => $this->htmlResponse()));
        $id = $response->getHeaderLine(ProfilerMiddleware::HEADER);
        self::assertStringContainsString('href="/dev/profiler/' . $id . '"', (string) $response->getBody());
        $endpoint = new ProfilerEndpoint($profiler, $this->http, $this->http);
        self::assertSame(200, $endpoint->process($this->request('GET', '/dev/profiler/' . $id), $this->notFoundHandler())->getStatusCode());
        self::assertSame('application 404', (string) $endpoint->process($this->request('GET', '/_profiler/' . $id), $this->notFoundHandler())->getBody());
    }
}
