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
        $files = self::filesIn($path);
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
        mkdir($path);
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
        $files = self::filesIn($path);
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
        $files = self::filesIn($path);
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
        foreach ([fn () => new FileProfileStore(''), fn () => new FileProfileStore("/tmp/a\0b"), fn () => new FileProfileStore('/tmp/x', 0), fn () => new FileProfileStore('/tmp/x', 50, 10)] as $factory) {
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
