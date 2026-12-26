<?php

declare(strict_types=1);

namespace GouveaTech\Profiler\Profile;

use GouveaTech\Profiler\Exception\ProfileStorageException;
use GouveaTech\Profiler\Redaction\Sanitizer;

/**
 * One finished, already redacted request profile.
 *
 * Profiles are built from sanitized values only, so storing or rendering them never needs a second redaction
 * pass. {@see self::fromArray()} validates every field again because the storage directory is outside the
 * profiler's control.
 *
 * @phpstan-type QueryRow array{sql: string, ms: float, parameters: int, error: ?string}
 * @phpstan-type RepeatedRow array{sql: string, count: int, ms: float}
 * @phpstan-type EventRow array{event: string, ms: float}
 * @phpstan-type RouteRow array{method: string, path: string, name: ?string}
 * @phpstan-type ExceptionRow array{class: string, message: string, file: string, line: int}
 * @phpstan-type ContainerStats array{definitions: int, aliases: int, by_kind: array<string, int>, by_lifetime: array<string, int>, frozen: bool, active_scopes: int, ids: list<string>}
 * @phpstan-type SessionInfo array{active: bool, count: int, keys: list<string>}
 */
final class Profile
{
    public const SCHEMA = 1;
    public const ID_PATTERN = '/\A[a-f0-9]{32}\z/';
    private const MAX_ITEMS = 10_000;
    private const MAX_STRING_BYTES = 65_536;

    /**
     * @param list<string>          $queryKeys
     * @param list<string>          $routeParameters
     * @param list<RouteRow>        $routes
     * @param ContainerStats|null   $container
     * @param list<QueryRow>        $queries
     * @param list<RepeatedRow>     $repeatedQueries
     * @param list<EventRow>        $events
     * @param SessionInfo|null      $session
     * @param list<ExceptionRow>    $exceptions
     */
    public function __construct(
        public readonly string $id,
        public readonly string $createdAt,
        public readonly string $method,
        public readonly string $path,
        public readonly array $queryKeys,
        public readonly int $status,
        public readonly string $contentType,
        public readonly ?float $bootMs,
        public readonly float $appMs,
        public readonly ?float $totalMs,
        public readonly int $peakMemoryBytes,
        public readonly ?string $routeName,
        public readonly array $routeParameters,
        public readonly bool $routeMatched,
        public readonly array $routes,
        public readonly int $routesTotal,
        public readonly ?array $container,
        public readonly array $queries,
        public readonly int $queriesTotal,
        public readonly float $queriesMs,
        public readonly array $repeatedQueries,
        public readonly array $events,
        public readonly int $eventsTotal,
        public readonly ?array $session,
        public readonly array $exceptions,
        public readonly bool $truncated,
    ) {
        if (preg_match(self::ID_PATTERN, $id) !== 1) {
            throw new ProfileStorageException('A profile id must be 32 lower-case hexadecimal characters.');
        }
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'schema' => self::SCHEMA,
            'id' => $this->id,
            'created_at' => $this->createdAt,
            'request' => [
                'method' => $this->method,
                'path' => $this->path,
                'query_keys' => $this->queryKeys,
                'status' => $this->status,
                'content_type' => $this->contentType,
            ],
            'timing' => ['boot_ms' => $this->bootMs, 'app_ms' => $this->appMs, 'total_ms' => $this->totalMs],
            'memory' => ['peak_bytes' => $this->peakMemoryBytes],
            'route' => ['name' => $this->routeName, 'parameters' => $this->routeParameters, 'matched' => $this->routeMatched],
            'routes' => $this->routes,
            'routes_total' => $this->routesTotal,
            'container' => $this->container,
            'queries' => $this->queries,
            'queries_total' => $this->queriesTotal,
            'queries_ms' => $this->queriesMs,
            'repeated_queries' => $this->repeatedQueries,
            'events' => $this->events,
            'events_total' => $this->eventsTotal,
            'session' => $this->session,
            'exceptions' => $this->exceptions,
            'truncated' => $this->truncated,
        ];
    }

    /**
     * A smaller copy used when a profile exceeds the storage limit: the route table and service ids are dropped
     * and only the first $keepQueries queries and $keepEvents events are kept. Totals stay exact.
     */
    public function compacted(int $keepQueries, int $keepEvents): self
    {
        $container = $this->container;
        if ($container !== null) {
            $container['ids'] = [];
        }

        return new self(
            $this->id, $this->createdAt, $this->method, $this->path, $this->queryKeys, $this->status,
            $this->contentType, $this->bootMs, $this->appMs, $this->totalMs, $this->peakMemoryBytes,
            $this->routeName, $this->routeParameters, $this->routeMatched, [], $this->routesTotal, $container,
            array_slice($this->queries, 0, max(0, $keepQueries)), $this->queriesTotal, $this->queriesMs,
            array_slice($this->repeatedQueries, 0, max(0, min(20, $keepQueries))),
            array_slice($this->events, 0, max(0, $keepEvents)), $this->eventsTotal, $this->session,
            $this->exceptions, true,
        );
    }

    /** Rebuilds a profile from stored data, rejecting anything that does not match the schema. */
    public static function fromArray(mixed $data): self
    {
        $data = self::map($data);
        if (($data['schema'] ?? null) !== self::SCHEMA) {
            throw new ProfileStorageException('The stored profile uses an unknown schema.');
        }
        foreach (['routes', 'queries', 'repeated_queries', 'events', 'exceptions'] as $key) {
            self::items($data[$key] ?? null);
        }
        $request = self::map($data['request'] ?? null);
        $timing = self::map($data['timing'] ?? null);
        $memory = self::map($data['memory'] ?? null);
        $route = self::map($data['route'] ?? null);

        $routes = [];
        foreach (self::items($data['routes'] ?? null) as $row) {
            $row = self::map($row);
            $routes[] = ['method' => self::string($row['method'] ?? null), 'path' => self::string($row['path'] ?? null), 'name' => self::nullableString($row['name'] ?? null)];
        }
        $queries = [];
        foreach (self::items($data['queries'] ?? null) as $row) {
            $row = self::map($row);
            $queries[] = [
                'sql' => self::string($row['sql'] ?? null),
                'ms' => self::float($row['ms'] ?? null),
                'parameters' => self::int($row['parameters'] ?? null),
                'error' => self::nullableString($row['error'] ?? null),
            ];
        }
        $repeated = [];
        foreach (self::items($data['repeated_queries'] ?? null) as $row) {
            $row = self::map($row);
            $repeated[] = ['sql' => self::string($row['sql'] ?? null), 'count' => self::int($row['count'] ?? null), 'ms' => self::float($row['ms'] ?? null)];
        }
        $events = [];
        foreach (self::items($data['events'] ?? null) as $row) {
            $row = self::map($row);
            $events[] = ['event' => self::string($row['event'] ?? null), 'ms' => self::float($row['ms'] ?? null)];
        }
        $exceptions = [];
        foreach (self::items($data['exceptions'] ?? null) as $row) {
            $row = self::map($row);
            $exceptions[] = [
                'class' => self::string($row['class'] ?? null),
                'message' => self::string($row['message'] ?? null),
                'file' => self::string($row['file'] ?? null),
                'line' => self::int($row['line'] ?? null),
            ];
        }
        $container = null;
        if (($data['container'] ?? null) !== null) {
            $raw = self::map($data['container']);
            $container = [
                'definitions' => self::int($raw['definitions'] ?? null),
                'aliases' => self::int($raw['aliases'] ?? null),
                'by_kind' => self::counts($raw['by_kind'] ?? null),
                'by_lifetime' => self::counts($raw['by_lifetime'] ?? null),
                'frozen' => self::bool($raw['frozen'] ?? null),
                'active_scopes' => self::int($raw['active_scopes'] ?? null),
                'ids' => self::strings($raw['ids'] ?? null),
            ];
        }
        $session = null;
        if (($data['session'] ?? null) !== null) {
            $raw = self::map($data['session']);
            $session = ['active' => self::bool($raw['active'] ?? null), 'count' => self::int($raw['count'] ?? null), 'keys' => self::strings($raw['keys'] ?? null)];
        }

        $profile = new self(
            self::string($data['id'] ?? null),
            self::string($data['created_at'] ?? null),
            self::string($request['method'] ?? null),
            self::string($request['path'] ?? null),
            self::strings($request['query_keys'] ?? null),
            self::int($request['status'] ?? null),
            self::string($request['content_type'] ?? null),
            self::nullableFloat($timing['boot_ms'] ?? null),
            self::float($timing['app_ms'] ?? null),
            self::nullableFloat($timing['total_ms'] ?? null),
            self::int($memory['peak_bytes'] ?? null),
            self::nullableString($route['name'] ?? null),
            self::strings($route['parameters'] ?? null),
            self::bool($route['matched'] ?? null),
            $routes,
            self::int($data['routes_total'] ?? null),
            $container,
            $queries,
            self::int($data['queries_total'] ?? null),
            self::float($data['queries_ms'] ?? null),
            $repeated,
            $events,
            self::int($data['events_total'] ?? null),
            $session,
            $exceptions,
            self::bool($data['truncated'] ?? null),
        );

        return $profile->redactedAfterRead();
    }

    private function redactedAfterRead(): self
    {
        $sanitizer = new Sanitizer();
        $routes = [];
        foreach ($this->routes as $route) {
            $routes[] = [
                'method' => $sanitizer->text($route['method'], 16),
                'path' => $sanitizer->path($route['path']),
                'name' => $route['name'] === null ? null : $sanitizer->text($route['name'], 256),
            ];
        }
        $container = $this->container === null ? null : [
            'definitions' => $this->container['definitions'],
            'aliases' => $this->container['aliases'],
            'by_kind' => self::redactedCounts($this->container['by_kind'], $sanitizer),
            'by_lifetime' => self::redactedCounts($this->container['by_lifetime'], $sanitizer),
            'frozen' => $this->container['frozen'],
            'active_scopes' => $this->container['active_scopes'],
            'ids' => $sanitizer->keys($this->container['ids'], 100),
        ];
        $queries = [];
        foreach ($this->queries as $query) {
            $queries[] = [
                'sql' => $sanitizer->sql($query['sql']),
                'ms' => $query['ms'],
                'parameters' => $query['parameters'],
                'error' => $query['error'] === null ? null : $sanitizer->text($query['error'], 256),
            ];
        }
        $repeatedQueries = [];
        foreach ($this->repeatedQueries as $query) {
            $repeatedQueries[] = ['sql' => $sanitizer->sql($query['sql']), 'count' => $query['count'], 'ms' => $query['ms']];
        }
        $events = [];
        foreach ($this->events as $event) {
            $events[] = ['event' => $sanitizer->text($event['event'], 256), 'ms' => $event['ms']];
        }
        $session = $this->session;
        if ($session !== null) {
            $session['keys'] = $sanitizer->keys($session['keys'], 100);
        }
        $exceptions = [];
        foreach ($this->exceptions as $exception) {
            $exceptions[] = [
                'class' => $sanitizer->text($exception['class'], 256),
                'message' => $sanitizer->text($exception['message'], 1024),
                'file' => $sanitizer->text($exception['file'], 512),
                'line' => $exception['line'],
            ];
        }

        return new self(
            $this->id,
            $sanitizer->text($this->createdAt, 64),
            $sanitizer->text($this->method, 16),
            $sanitizer->path($this->path),
            $sanitizer->keys($this->queryKeys, 50),
            $this->status,
            $sanitizer->contentType($this->contentType),
            $this->bootMs,
            $this->appMs,
            $this->totalMs,
            $this->peakMemoryBytes,
            $this->routeName === null ? null : $sanitizer->text($this->routeName, 256),
            $sanitizer->keys($this->routeParameters, 32),
            $this->routeMatched,
            $routes,
            $this->routesTotal,
            $container,
            $queries,
            $this->queriesTotal,
            $this->queriesMs,
            $repeatedQueries,
            $events,
            $this->eventsTotal,
            $session,
            $exceptions,
            $this->truncated,
        );
    }

    /**
     * @param array<string, int> $counts
     * @return array<string, int>
     */
    private static function redactedCounts(array $counts, Sanitizer $sanitizer): array
    {
        $result = [];
        foreach ($counts as $name => $count) {
            $name = $sanitizer->text($name, 64);
            $result[$name] = ($result[$name] ?? 0) + $count;
        }
        ksort($result);

        return $result;
    }

    /** @return array<array-key, mixed> */
    private static function map(mixed $value): array
    {
        if (!is_array($value)) {
            throw new ProfileStorageException('The stored profile is malformed.');
        }

        return $value;
    }

    /** @return list<mixed> */
    private static function items(mixed $value): array
    {
        if (!is_array($value) || !array_is_list($value) || count($value) > self::MAX_ITEMS) {
            throw new ProfileStorageException('The stored profile is malformed.');
        }

        return $value;
    }

    private static function string(mixed $value): string
    {
        if (!is_string($value) || strlen($value) > self::MAX_STRING_BYTES) {
            throw new ProfileStorageException('The stored profile is malformed.');
        }

        return $value;
    }

    private static function nullableString(mixed $value): ?string
    {
        return $value === null ? null : self::string($value);
    }

    private static function int(mixed $value): int
    {
        if (!is_int($value)) {
            throw new ProfileStorageException('The stored profile is malformed.');
        }

        return $value;
    }

    private static function float(mixed $value): float
    {
        if (!is_float($value) && !is_int($value)) {
            throw new ProfileStorageException('The stored profile is malformed.');
        }

        return (float) $value;
    }

    private static function nullableFloat(mixed $value): ?float
    {
        return $value === null ? null : self::float($value);
    }

    private static function bool(mixed $value): bool
    {
        if (!is_bool($value)) {
            throw new ProfileStorageException('The stored profile is malformed.');
        }

        return $value;
    }

    /** @return list<string> */
    private static function strings(mixed $value): array
    {
        $result = [];
        foreach (self::items($value) as $item) {
            $result[] = self::string($item);
        }

        return $result;
    }

    /** @return array<string, int> */
    private static function counts(mixed $value): array
    {
        $counts = self::map($value);
        if (count($counts) > self::MAX_ITEMS) {
            throw new ProfileStorageException('The stored profile is malformed.');
        }
        $result = [];
        foreach ($counts as $key => $count) {
            $result[(string) $key] = self::int($count);
        }

        return $result;
    }
}
