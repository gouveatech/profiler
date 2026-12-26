<?php

declare(strict_types=1);

namespace GouveaTech\Profiler\Tests;

use GouveaTech\Core\Environment\Environment;
use GouveaTech\DataLayer\Connection;
use GouveaTech\DataLayer\ConnectionConfig;
use GouveaTech\Profiler\Http\ProfilerEndpoint;
use GouveaTech\Profiler\Http\ProfilerMiddleware;
use GouveaTech\Profiler\Integration\Pdo\PdoProfiling;
use GouveaTech\Profiler\Profiler;
use GouveaTech\Profiler\ProfilerConfig;
use GouveaTech\Profiler\Redaction\Sanitizer;
use GouveaTech\Profiler\Session\SessionInspector;
use GouveaTech\Profiler\Storage\InMemoryProfileStore;
use GouveaTech\Profiler\View\PanelRenderer;
use Nyholm\Psr7\Uri;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use RuntimeException;

final class RedactionTest extends ProfilerTestCase
{
    /** @return iterable<string, array{string, string}> */
    public static function sqlCases(): iterable
    {
        yield 'string literal' => ["SELECT * FROM users WHERE password = 'hunter2'", 'SELECT * FROM users WHERE password = ?'];
        yield 'escaped quote' => ["SELECT 'it''s secret' AS a", 'SELECT ? AS a'];
        yield 'backslash escape' => ["SELECT 'a\\'b' FROM t", 'SELECT ? FROM t'];
        yield 'numbers' => ['SELECT * FROM cards WHERE number = 4111111111111111 AND cvv = 123 AND amount > 10.5', 'SELECT * FROM cards WHERE number = ? AND cvv = ? AND amount > ?'];
        yield 'negative and exponent' => ['SELECT -42, 1e10, 0x1F', 'SELECT -?, ?, ?'];
        yield 'identifiers with digits' => ['SELECT t1.col2 FROM table3 t1', 'SELECT t1.col2 FROM table3 t1'];
        yield 'placeholders' => ['SELECT * FROM users WHERE id = ? AND email = :email', 'SELECT * FROM users WHERE id = ? AND email = :email'];
        yield 'numbered placeholders' => ['SELECT * FROM t WHERE a = $1 AND b = $2', 'SELECT * FROM t WHERE a = $1 AND b = $2'];
        yield 'line comment' => ["SELECT 1 -- token=abc123\nFROM t", 'SELECT ? /* ? */ FROM t'];
        yield 'hash comment' => ["SELECT a FROM t # pass: x\n", 'SELECT a FROM t /* ? */'];
        yield 'block comment' => ['SELECT /* api_key=sk_live_x */ a FROM t', 'SELECT /* ? */ a FROM t'];
        yield 'nested block comments' => ['SELECT /* outer /* api_key=inner-secret */ exposed=password=outer-secret */ 1', 'SELECT /* ? */ ?'];
        yield 'dollar quoted' => ['SELECT $$secret body$$, $tag$more secret$tag$', 'SELECT ?, ?'];
        yield 'identifier quotes kept' => ['SELECT "user_id" FROM "users"', 'SELECT "user_id" FROM "users"'];
        yield 'double-quoted value masked' => ['SELECT * FROM t WHERE token = "s3cr3t value!"', 'SELECT * FROM t WHERE token = ?'];
        yield 'backtick identifier kept' => ['SELECT `id` FROM `orders`', 'SELECT `id` FROM `orders`'];
        yield 'unterminated literal' => ["SELECT 'never closed secret", 'SELECT ?'];
        yield 'whitespace collapsed' => ["SELECT\n\t a\n FROM   t", 'SELECT a FROM t'];
    }

    #[DataProvider('sqlCases')]
    public function testSqlKeepsStructureAndMasksValues(string $sql, string $expected): void
    {
        self::assertSame($expected, (new Sanitizer())->sql($sql));
    }

    public function testLongSqlIsBounded(): void
    {
        $sanitized = (new Sanitizer())->sql('SELECT ' . str_repeat('column_name, ', 2000) . 'x FROM t');
        self::assertLessThanOrEqual(Sanitizer::MAX_SQL_BYTES + 64, strlen($sanitized));
    }

    public function testOversizedSqlIsOmittedBeforeParsing(): void
    {
        $sanitizer = new Sanitizer();
        self::assertSame('/* query omitted */', $sanitizer->sql('SELECT ' . str_repeat('x', Sanitizer::MAX_SQL_BYTES + 1) . " 'sql-overflow-secret'"));
    }

    public function testOversizedFreeTextAndPathsAreOmittedWithoutPartialSecrets(): void
    {
        $sanitizer = new Sanitizer();
        $path = '/' . str_repeat('x', 1003) . '/a1b2c3d4e5f6g7h8i9j0';

        self::assertSame('[path omitted]', $sanitizer->path($path));
        self::assertSame('[text omitted]', $sanitizer->text(str_repeat('ordinary text ', 100) . ' bearer-overflow-secret'));
    }

    public function testQueryKeysAreExtractedWithoutMaterializingValuesAndOversizedQueriesAreOmitted(): void
    {
        $profiler = $this->profiler(store: new InMemoryProfileStore());
        $request = $this->request()->withUri(new Uri('http://127.0.0.1/?page=2&sort.name=asc&filters[state]=active&token=query-secret-value'));
        self::assertTrue($profiler->begin($request));
        $profile = $profiler->end(200);
        self::assertNotNull($profile);
        self::assertSame(['page', 'sort_name', 'filters', '[REDACTED]'], $profile->queryKeys);

        $oversized = $this->profiler(store: new InMemoryProfileStore());
        $longRequest = $this->request()->withUri(new Uri('http://127.0.0.1/?' . str_repeat('page=1&', 3000)));
        self::assertTrue($oversized->begin($longRequest));
        $longProfile = $oversized->end(200);
        self::assertNotNull($longProfile);
        self::assertSame(['[query keys omitted]'], $longProfile->queryKeys);
    }

    public function testContentTypeParametersAreNotStored(): void
    {
        $store = new InMemoryProfileStore();
        $profiler = $this->profiler(store: $store);
        $response = $this->http->createResponse(200)
            ->withHeader('Content-Type', 'application/json; password=content-type-secret-882')
            ->withBody($this->http->createStream('{}'));
        (new ProfilerMiddleware($profiler, $this->http))->process($this->request(), $this->handler(static fn (): ResponseInterface => $response));
        $profile = $store->latest(1)[0] ?? null;

        self::assertNotNull($profile);
        self::assertSame('application/json', $profile->contentType);
        self::assertStringNotContainsString('content-type-secret-882', json_encode($profile->toArray(), JSON_THROW_ON_ERROR));
    }

    public function testPathsQueryKeysAndFreeTextAreRedacted(): void
    {
        $sanitizer = new Sanitizer();
        self::assertSame('/reset/{redacted}/confirm', $sanitizer->path('/reset/8f2c1d9e4b7a6c5d3e2f1a0b9c8d7e6f/confirm'));
        self::assertSame('/users/42/orders', $sanitizer->path('/users/42/orders'));
        self::assertSame('/', $sanitizer->path(''));
        self::assertSame(['page', '[REDACTED]', '[REDACTED]', '[REDACTED]', 'sort'], $sanitizer->keys(['page', 'token', 'api_key', 'abc123def456ghi789jkl0', 'sort']));
        self::assertStringNotContainsString('abc.def.ghi', $sanitizer->text('Authorization: Bearer abc.def.ghi-1234567890'));
        self::assertStringNotContainsString("\n", $sanitizer->text("line one\nline two"));
        self::assertTrue(Sanitizer::looksLikeToken('a1b2c3d4e5f6g7h8i9j0k1'));
        self::assertFalse(Sanitizer::looksLikeToken('a-perfectly-normal-slug'));
        self::assertFalse(Sanitizer::looksLikeToken('20261225'));
    }

    public function testSessionValuesAndIdAreNeverRead(): void
    {
        $inspector = SessionInspector::fromKeys(static fn (): array => ['user_id', 'csrf_token', 'cart', 'password_reset']);
        $info = $inspector->inspect(new Sanitizer());
        self::assertSame(['active' => true, 'count' => 4, 'keys' => ['user_id', '[REDACTED]', 'cart', '[REDACTED]']], $info);
        self::assertSame(['active' => false, 'count' => 0, 'keys' => []], SessionInspector::fromKeys(static fn (): ?array => null)->inspect(new Sanitizer()));
        $native = SessionInspector::native()->inspect(new Sanitizer());
        self::assertFalse($native['active'], 'No native session is started by the test process.');
    }

    public function testSessionKeyEnumerationStopsAtItsResourceLimit(): void
    {
        $iterations = 0;
        $source = static function () use (&$iterations): \Generator {
            while (true) {
                ++$iterations;
                yield new \stdClass();
            }
        };
        $info = SessionInspector::fromKeys(static fn (): \Generator => $source())->inspect(new Sanitizer());

        self::assertSame(10_000, $info['count']);
        self::assertSame(10_000, $iterations);
        self::assertSame([], $info['keys']);
    }

    public function testNoSecretReachesTheStoredProfileOrThePages(): void
    {
        $storage = $this->temporaryPath();
        $profiler = Profiler::fromEnvironment(new Environment(['APP_ENV' => 'local', 'DB_PASSWORD' => 'env-db-secret-991']), new ProfilerConfig($storage))
            ->withSession(SessionInspector::fromKeys(static fn (): array => ['csrf_token', 'user_id']));
        $connection = Connection::connect(ConnectionConfig::sqlite(':memory:', PdoProfiling::options($profiler)));
        $connection->executeStatement('CREATE TABLE users (id INTEGER PRIMARY KEY, email TEXT, password TEXT)');

        $secrets = [
            'bound-param-secret-777', 'literal-sql-secret-555', 'cookie-secret-333', 'bearer-secret-token-abcdef123456',
            'query-secret-value-222', '8f2c1d9e4b7a6c5d3e2f1a0b9c8d7e6f', 'exception-password-444', 'env-db-secret-991',
            'person@example.test',
        ];
        $request = $this->request('GET', '/reset/8f2c1d9e4b7a6c5d3e2f1a0b9c8d7e6f?token=query-secret-value-222&page=2', [
            'REMOTE_ADDR' => '127.0.0.1',
            'HTTP_COOKIE' => 'session=cookie-secret-333',
            'HTTP_AUTHORIZATION' => 'Bearer bearer-secret-token-abcdef123456',
        ])->withHeader('Cookie', 'session=cookie-secret-333')
            ->withHeader('Authorization', 'Bearer bearer-secret-token-abcdef123456')
            ->withCookieParams(['session' => 'cookie-secret-333'])
            ->withQueryParams(['token' => 'query-secret-value-222', 'page' => '2']);

        $middleware = new ProfilerMiddleware($profiler, $this->http);
        $handler = $this->handler(function (ServerRequestInterface $request) use ($connection): ResponseInterface {
            $connection->executeStatement('INSERT INTO users (email, password) VALUES (?, ?)', ['person@example.test', 'bound-param-secret-777']);
            $connection->select("SELECT id FROM users WHERE password = 'literal-sql-secret-555'");
            throw new RuntimeException('Login failed for password=exception-password-444 with Bearer bearer-secret-token-abcdef123456');
        });
        try {
            $middleware->process($request, $handler);
            self::fail('The application exception must be re-thrown.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('exception-password-444', $exception->getMessage(), 'The original exception reaches the application unchanged.');
        }

        $files = self::profileFilesIn($storage);
        self::assertCount(1, $files);
        $stored = (string) file_get_contents($files[0]);
        $profile = $profiler->store()?->latest(1)[0] ?? null;
        self::assertNotNull($profile);
        $html = (new PanelRenderer())->detail($profile) . (new PanelRenderer())->index([$profile]) . (new PanelRenderer())->toolbar($profile);
        foreach ($secrets as $secret) {
            self::assertStringNotContainsString($secret, $stored, 'Stored profile leaked: ' . $secret);
            self::assertStringNotContainsString($secret, $html, 'Rendered page leaked: ' . $secret);
        }
        self::assertSame('/reset/{redacted}', $profile->path);
        self::assertSame(['[REDACTED]', 'page'], $profile->queryKeys);
        self::assertSame(2, $profile->queries[0]['parameters'] ?? null, 'The number of bound values is kept, never the values.');
        self::assertSame('SELECT id FROM users WHERE password = ?', $profile->queries[1]['sql'] ?? null);
        self::assertCount(2, $profile->queries, 'The CREATE TABLE ran before the request and must not be recorded.');
        self::assertSame(500, $profile->status);
        self::assertSame(RuntimeException::class, $profile->exceptions[0]['class'] ?? null);
        self::assertStringContainsString('[REDACTED]', $profile->exceptions[0]['message']);
        self::assertSame(['[REDACTED]', 'user_id'], $profile->session['keys'] ?? null);
    }

    public function testRenderedValuesAreEscaped(): void
    {
        $profiler = $this->profiler();
        $middleware = new ProfilerMiddleware($profiler, $this->http);
        $middleware->process(
            $this->request('GET', '/%3Cscript%3Ealert(1)%3C%2Fscript%3E?%3Cimg%20src%3Dx%3E=1'),
            $this->handler(fn (): ResponseInterface => $this->http->createResponse(200)->withHeader('Content-Type', 'text/html"><script>alert(2)</script>')),
        );
        $profile = $profiler->store()?->latest(1)[0] ?? null;
        self::assertNotNull($profile);
        $endpoint = new ProfilerEndpoint($profiler, $this->http, $this->http);
        foreach (['/_profiler', '/_profiler/' . $profile->id] as $path) {
            $html = (string) $endpoint->process($this->request('GET', $path), $this->notFoundHandler())->getBody();
            self::assertStringNotContainsString('<script', $html);
            self::assertStringNotContainsString('<img', $html);
        }
    }
}
