<?php

declare(strict_types=1);

namespace GouveaTech\Profiler\Profile;

use GouveaTech\Profiler\Redaction\Sanitizer;
use Throwable;

/**
 * Collects one request. It only ever receives values that it sanitizes on arrival, so nothing raw is kept in
 * memory longer than the call that recorded it. Every list is bounded; overflow is counted, not stored.
 *
 * @internal created and finished by {@see \GouveaTech\Profiler\Profiler}
 *
 * @phpstan-import-type QueryRow from Profile
 * @phpstan-import-type EventRow from Profile
 * @phpstan-import-type ExceptionRow from Profile
 * @phpstan-import-type RouteRow from Profile
 * @phpstan-import-type ContainerStats from Profile
 * @phpstan-import-type SessionInfo from Profile
 */
final class ProfileRecorder
{
    private const MAX_EXCEPTIONS = 5;

    private readonly int $startedAtHr;
    private readonly float $startedAtWall;

    /** @var list<QueryRow> */
    private array $queries = [];
    private int $queriesTotal = 0;
    private float $queriesMs = 0.0;
    /** @var list<EventRow> */
    private array $events = [];
    private int $eventsTotal = 0;
    /** @var list<ExceptionRow> */
    private array $exceptions = [];
    private ?string $routeName = null;
    /** @var list<string> */
    private array $routeParameters = [];
    private bool $routeMatched = false;

    /**
     * @param list<string> $queryKeys
     */
    public function __construct(
        public readonly string $id,
        private readonly Sanitizer $sanitizer,
        private readonly string $method,
        private readonly string $path,
        private readonly array $queryKeys,
        private readonly ?float $requestStartedAt,
        private readonly int $maxQueries,
        private readonly int $maxEvents,
    ) {
        $this->startedAtHr = hrtime(true);
        $this->startedAtWall = microtime(true);
    }

    public function recordQuery(#[\SensitiveParameter] string $sql, int $durationNs, int $parameterCount, ?string $errorClass): void
    {
        ++$this->queriesTotal;
        $ms = self::ms($durationNs);
        $this->queriesMs += $ms;
        if (count($this->queries) >= $this->maxQueries) {
            return;
        }
        $this->queries[] = [
            'sql' => $this->sanitizer->sql($sql),
            'ms' => $ms,
            'parameters' => max(0, $parameterCount),
            'error' => $errorClass === null ? null : $this->sanitizer->text($errorClass, 256),
        ];
    }

    public function recordEvent(string $eventClass, int $durationNs): void
    {
        ++$this->eventsTotal;
        if (count($this->events) >= $this->maxEvents) {
            return;
        }
        $this->events[] = ['event' => $this->sanitizer->text($eventClass, 256), 'ms' => self::ms($durationNs)];
    }

    /** @param iterable<mixed> $parameterNames names only; route parameter values are never recorded */
    public function recordRoute(?string $name, iterable $parameterNames): void
    {
        $this->routeMatched = true;
        $this->routeName = $name === null ? null : $this->sanitizer->text($name, 256);
        $this->routeParameters = $this->sanitizer->keys($parameterNames, 32);
    }

    public function recordException(Throwable $exception): void
    {
        if (count($this->exceptions) >= self::MAX_EXCEPTIONS) {
            return;
        }
        $this->exceptions[] = [
            'class' => $this->sanitizer->text(get_debug_type($exception), 256),
            'message' => $this->sanitizer->text($exception->getMessage(), 1024),
            'file' => $this->sanitizer->text($exception->getFile(), 512),
            'line' => $exception->getLine(),
        ];
    }

    /**
     * @param list<RouteRow>      $routes
     * @param ContainerStats|null $container
     * @param SessionInfo|null    $session
     */
    public function finish(
        int $status,
        string $contentType,
        array $routes,
        int $routesTotal,
        ?array $container,
        ?array $session,
    ): Profile {
        $appMs = self::ms(hrtime(true) - $this->startedAtHr);
        $bootMs = null;
        if ($this->requestStartedAt !== null) {
            $boot = ($this->startedAtWall - $this->requestStartedAt) * 1000;
            $bootMs = $boot >= 0 && $boot <= 600_000 ? round($boot, 3) : null;
        }

        $groups = [];
        foreach ($this->queries as $query) {
            $groups[$query['sql']] ??= ['sql' => $query['sql'], 'count' => 0, 'ms' => 0.0];
            ++$groups[$query['sql']]['count'];
            $groups[$query['sql']]['ms'] += $query['ms'];
        }
        $repeated = array_values(array_filter($groups, static fn (array $group): bool => $group['count'] > 1));
        usort($repeated, static fn (array $left, array $right): int => [$right['count'], $right['ms']] <=> [$left['count'], $left['ms']]);
        $repeated = array_map(static fn (array $group): array => ['sql' => $group['sql'], 'count' => $group['count'], 'ms' => round($group['ms'], 3)], array_slice($repeated, 0, 20));

        return new Profile(
            $this->id,
            gmdate('Y-m-d\TH:i:s\Z', (int) $this->startedAtWall),
            $this->method,
            $this->path,
            $this->queryKeys,
            $status,
            $this->sanitizer->contentType($contentType),
            $bootMs,
            $appMs,
            $bootMs === null ? null : round($bootMs + $appMs, 3),
            memory_get_peak_usage(true),
            $this->routeName,
            $this->routeParameters,
            $this->routeMatched,
            $routes,
            $routesTotal,
            $container,
            $this->queries,
            $this->queriesTotal,
            round($this->queriesMs, 3),
            $repeated,
            $this->events,
            $this->eventsTotal,
            $session,
            $this->exceptions,
            $this->queriesTotal > count($this->queries) || $this->eventsTotal > count($this->events) || $routesTotal > count($routes),
        );
    }

    private static function ms(int $nanoseconds): float
    {
        return round(max(0, $nanoseconds) / 1_000_000, 3);
    }
}
