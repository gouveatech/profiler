<?php

declare(strict_types=1);

namespace GouveaTech\Profiler\Tests;

use ArrayObject;
use GouveaTech\Core\Container\Container;
use GouveaTech\Core\Container\Lifetime;
use GouveaTech\DataLayer\Connection;
use GouveaTech\DataLayer\ConnectionConfig;
use GouveaTech\DataLayer\Exception\QueryException;
use GouveaTech\Events\EventDispatcher;
use GouveaTech\Events\InstrumentedEventDispatcher;
use GouveaTech\Events\ListenerRegistry;
use GouveaTech\Http\Factory\ResponseFactory;
use GouveaTech\Http\Routing\ControllerResolver;
use GouveaTech\Http\Routing\RouteGroup;
use GouveaTech\Http\Routing\Router;
use GouveaTech\Profiler\Http\ProfilerMiddleware;
use GouveaTech\Profiler\Http\RouteInfoMiddleware;
use GouveaTech\Profiler\Integration\Events\EventsInstrumentation;
use GouveaTech\Profiler\Integration\Pdo\PdoProfiling;
use GouveaTech\Profiler\Profile\Profile;
use GouveaTech\Profiler\Profiler;
use GouveaTech\Profiler\Storage\InMemoryProfileStore;
use PDO;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use stdClass;

final class InstrumentationTest extends ProfilerTestCase
{
    public function testAFullRequestIsRecordedWithRouteContainerSqlEventsAndTiming(): void
    {
        $store = new InMemoryProfileStore();
        $container = new Container();
        $container->bind(ArrayObject::class, lifetime: Lifetime::SINGLETON);
        $container->alias('cache.store', ArrayObject::class);
        $container->instance('config.answer', 42);
        $responses = new ResponseFactory($this->http, $this->http);
        $router = new Router($responses, new ControllerResolver($container));
        $profiler = $this->profiler(store: $store)->withContainer($container)->withRouter($router);

        $connection = Connection::connect(ConnectionConfig::sqlite(':memory:', PdoProfiling::options($profiler)));
        $connection->executeStatement('CREATE TABLE posts (id INTEGER PRIMARY KEY, title TEXT)');
        $connection->executeStatement('INSERT INTO posts (title) VALUES (?), (?), (?)', ['a', 'b', 'c']);

        $registry = new ListenerRegistry();
        $registry->addListener(stdClass::class, static function (stdClass $event): void {
        });
        $events = new InstrumentedEventDispatcher(new EventDispatcher($registry), new EventsInstrumentation($profiler));

        $router->group('', function (RouteGroup $group) use ($connection, $events, $responses): void {
            $group->get('/posts/{id}', function (ServerRequestInterface $request) use ($connection, $events, $responses): ResponseInterface {
                foreach ([1, 2, 3] as $id) {
                    $connection->fetchOne('SELECT id, title FROM posts WHERE id = ?', [$id]);
                }
                $connection->scalar('SELECT COUNT(*) FROM posts');
                $events->dispatch(new stdClass());

                return $responses->html('<!doctype html><html><body><h1>Post</h1></body></html>');
            })->name('posts.show');
            $group->get('/about', fn (): ResponseInterface => $responses->text('about'));
        }, [new RouteInfoMiddleware($profiler)]);

        $startedAt = microtime(true) - 0.25;
        $response = (new ProfilerMiddleware($profiler, $this->http))->process(
            $this->request('GET', '/posts/7?tab=comments', ['REMOTE_ADDR' => '127.0.0.1', 'REQUEST_TIME_FLOAT' => $startedAt]),
            $router,
        );

        self::assertSame(200, $response->getStatusCode());
        $id = $response->getHeaderLine(ProfilerMiddleware::HEADER);
        $profile = $store->find($id);
        self::assertInstanceOf(Profile::class, $profile);
        self::assertSame('GET', $profile->method);
        self::assertSame('/posts/7', $profile->path);
        self::assertSame(['tab'], $profile->queryKeys);
        self::assertStringStartsWith('text/html', $profile->contentType);

        self::assertTrue($profile->routeMatched);
        self::assertSame('posts.show', $profile->routeName);
        self::assertSame(['id'], $profile->routeParameters, 'Parameter names are kept and the value 7 is not.');
        self::assertSame(2, $profile->routesTotal);
        self::assertSame(['method' => 'GET', 'path' => '/posts/{id}', 'name' => 'posts.show'], $profile->routes[0] ?? null);

        self::assertSame(4, $profile->queriesTotal, 'Statements run before the request are not part of it.');
        self::assertSame('SELECT id, title FROM posts WHERE id = ?', $profile->queries[0]['sql']);
        self::assertSame(1, $profile->queries[0]['parameters']);
        self::assertSame([['sql' => 'SELECT id, title FROM posts WHERE id = ?', 'count' => 3, 'ms' => $profile->repeatedQueries[0]['ms'] ?? -1.0]], $profile->repeatedQueries);
        self::assertGreaterThanOrEqual(0.0, $profile->queriesMs);

        self::assertSame(1, $profile->eventsTotal);
        self::assertSame(stdClass::class, $profile->events[0]['event'] ?? null);

        self::assertNotNull($profile->container);
        self::assertSame(2, $profile->container['definitions']);
        self::assertSame(1, $profile->container['aliases']);
        self::assertSame([ArrayObject::class, 'cache.store', 'config.answer'], $profile->container['ids']);
        self::assertSame(0, $profile->container['active_scopes']);

        self::assertNotNull($profile->bootMs);
        self::assertGreaterThanOrEqual(240.0, $profile->bootMs, 'Boot time runs from REQUEST_TIME_FLOAT to the middleware.');
        self::assertGreaterThan(0.0, $profile->appMs);
        self::assertEqualsWithDelta($profile->bootMs + $profile->appMs, (float) $profile->totalMs, 0.01);
        self::assertGreaterThan(0, $profile->peakMemoryBytes);
        self::assertFalse($profile->truncated);
    }

    public function testUnusableRequestTimesAreIgnored(): void
    {
        foreach (['future' => microtime(true) + 60, 'ancient' => microtime(true) - 3600, 'string' => '1700000000.5', 'zero' => 0, 'negative' => -5.0] as $case => $value) {
            $store = new InMemoryProfileStore();
            $profiler = $this->profiler(store: $store);
            (new ProfilerMiddleware($profiler, $this->http))->process(
                $this->request('GET', '/', ['REMOTE_ADDR' => '127.0.0.1', 'REQUEST_TIME_FLOAT' => $value]),
                $this->handler(fn (): ResponseInterface => $this->http->createResponse(204)),
            );
            $profile = $store->latest(1)[0] ?? null;
            self::assertNotNull($profile, $case);
            self::assertNull($profile->bootMs, $case);
            self::assertNull($profile->totalMs, $case);
        }
    }

    public function testStatementsThatFailToPrepareAreNotRecordedAndTheErrorReachesTheApplication(): void
    {
        $store = new InMemoryProfileStore();
        $profiler = $this->profiler(store: $store);
        $connection = Connection::connect(ConnectionConfig::sqlite(':memory:', PdoProfiling::options($profiler)));
        $thrown = null;
        (new ProfilerMiddleware($profiler, $this->http))->process($this->request(), $this->handler(function () use ($connection, &$thrown): ResponseInterface {
            try {
                $connection->select('SELECT * FROM missing_table WHERE secret = ?', ['value']);
            } catch (QueryException $exception) {
                $thrown = $exception;
            }

            return $this->http->createResponse(500);
        }));
        self::assertInstanceOf(QueryException::class, $thrown, 'The application still receives the DataLayer exception.');
        $profile = $store->latest(1)[0] ?? null;
        self::assertNotNull($profile);
        // SQLite rejects a missing table when the statement is prepared, before ProfilingStatement::execute() runs:
        // a statement that never executes is not recorded (documented limitation).
        self::assertSame(0, $profile->queriesTotal);
        self::assertSame(500, $profile->status);
    }

    public function testExecuteErrorsAreRecordedWithTheExceptionClass(): void
    {
        $store = new InMemoryProfileStore();
        $profiler = $this->profiler(store: $store);
        $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION] + PdoProfiling::options($profiler));
        $pdo->exec('CREATE TABLE t (id INTEGER PRIMARY KEY)');
        (new ProfilerMiddleware($profiler, $this->http))->process($this->request(), $this->handler(function () use ($pdo): ResponseInterface {
            $statement = $pdo->prepare('INSERT INTO t (id) VALUES (:id)');
            $statement->bindValue(':id', 1, PDO::PARAM_INT);
            $statement->execute();
            try {
                $statement->execute();
            } catch (\PDOException) {
                // Duplicate primary key, raised by execute().
            }
            $named = $pdo->prepare('SELECT id FROM t WHERE id = :id');
            $named->execute(['id' => 1]);

            return $this->http->createResponse(200);
        }));
        $profile = $store->latest(1)[0] ?? null;
        self::assertNotNull($profile);
        self::assertSame(3, $profile->queriesTotal);
        self::assertNull($profile->queries[0]['error']);
        self::assertSame('PDOException', $profile->queries[1]['error']);
        self::assertSame(1, $profile->queries[2]['parameters']);
        self::assertSame('INSERT INTO t (id) VALUES (:id)', $profile->queries[0]['sql']);
    }

    public function testPdoWithoutProfilingKeepsTheNativeStatementClass(): void
    {
        $profiler = $this->profiler(['APP_ENV' => 'production']);
        $pdo = new PDO('sqlite::memory:', null, null, PdoProfiling::options($profiler));
        self::assertSame(\PDOStatement::class, get_class($pdo->prepare('SELECT 1')));
    }

    public function testToolbarIsInjectedOnlyIntoCompleteUncompressedHtml(): void
    {
        $profiler = $this->profiler(store: new InMemoryProfileStore());
        $middleware = new ProfilerMiddleware($profiler, $this->http);

        $html = $middleware->process($this->request(), $this->handler(fn (): ResponseInterface => $this->htmlResponse()->withHeader('Content-Length', '83')));
        $body = (string) $html->getBody();
        self::assertStringContainsString('class="gt-profiler-bar"', $body);
        self::assertStringContainsString('href="/_profiler/' . $html->getHeaderLine(ProfilerMiddleware::HEADER) . '"', $body);
        self::assertLessThan(strripos($body, '</body>'), strpos($body, 'gt-profiler-bar'));
        self::assertSame((string) strlen($body), $html->getHeaderLine('Content-Length'));
        self::assertStringNotContainsString('<script', $body, 'The toolbar needs no JavaScript.');

        $untouched = [
            'json' => fn (): ResponseInterface => $this->http->createResponse(200)->withHeader('Content-Type', 'application/json')->withBody($this->http->createStream('{"a":"</body>"}')),
            'compressed' => fn (): ResponseInterface => $this->htmlResponse()->withHeader('Content-Encoding', 'gzip'),
            'attachment' => fn (): ResponseInterface => $this->htmlResponse()->withHeader('Content-Disposition', 'attachment; filename="a.html"'),
            'fragment' => fn (): ResponseInterface => $this->htmlResponse('<p>No closing body tag</p>'),
            'too large' => fn (): ResponseInterface => $this->htmlResponse('<html><body>' . str_repeat('x', 6_000_000) . '</body></html>'),
            'no content type' => fn (): ResponseInterface => $this->http->createResponse(200)->withBody($this->http->createStream('<body></body>')),
        ];
        foreach ($untouched as $case => $factory) {
            $response = $middleware->process($this->request(), $this->handler($factory));
            self::assertStringNotContainsString('gt-profiler-bar', (string) $response->getBody(), $case);
            self::assertTrue($response->hasHeader(ProfilerMiddleware::HEADER), $case);
        }
    }

    public function testAnUntouchedHtmlBodyIsHandedBackFromItsStart(): void
    {
        $profiler = $this->profiler(store: new InMemoryProfileStore());
        $response = (new ProfilerMiddleware($profiler, $this->http))->process(
            $this->request(),
            $this->handler(fn (): ResponseInterface => $this->htmlResponse('<p>A fragment without a closing body tag</p>')),
        );
        self::assertTrue($response->hasHeader(ProfilerMiddleware::HEADER));
        self::assertSame(0, $response->getBody()->tell(), 'An emitter that does not rewind must still send the whole body.');
        self::assertSame('<p>A fragment without a closing body tag</p>', $response->getBody()->getContents());
    }

    public function testToolbarCanBeDisabled(): void
    {
        $profiler = $this->profiler(store: new InMemoryProfileStore(), config: new \GouveaTech\Profiler\ProfilerConfig($this->temporaryPath(), injectToolbar: false));
        $response = (new ProfilerMiddleware($profiler, $this->http))->process($this->request(), $this->handler(fn (): ResponseInterface => $this->htmlResponse()));
        self::assertStringNotContainsString('gt-profiler-bar', (string) $response->getBody());
        self::assertTrue($response->hasHeader(ProfilerMiddleware::HEADER));
    }

    public function testRouteInfoIsOptional(): void
    {
        $store = new InMemoryProfileStore();
        $profiler = $this->profiler(store: $store);
        (new ProfilerMiddleware($profiler, $this->http))->process($this->request(), $this->handler(fn (): ResponseInterface => $this->http->createResponse(200)));
        $profile = $store->latest(1)[0] ?? null;
        self::assertNotNull($profile);
        self::assertFalse($profile->routeMatched);
        self::assertNull($profile->container);
        self::assertNull($profile->session);
        self::assertSame([], $profile->routes);
    }

    public function testDisabledProfilerIgnoresIntegrations(): void
    {
        $disabled = Profiler::fromEnvironment(new \GouveaTech\Core\Environment\Environment(['APP_ENV' => 'production']), new \GouveaTech\Profiler\ProfilerConfig($this->temporaryPath()));
        $configured = $disabled->withContainer(new Container());
        self::assertNotSame($disabled, $configured);
        self::assertFalse($configured->isEnabled());
        $route = new RouteInfoMiddleware($configured);
        $response = $route->process($this->request(), $this->handler(fn (): ResponseInterface => $this->http->createResponse(201)));
        self::assertSame(201, $response->getStatusCode());
        (new EventsInstrumentation($configured))->dispatchCompleted(new stdClass(), 10);
        self::assertFalse($configured->isRecording());
    }
}
