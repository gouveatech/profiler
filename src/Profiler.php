<?php

declare(strict_types=1);

namespace GouveaTech\Profiler;

use GouveaTech\Core\Container\Container;
use GouveaTech\Core\Environment\Environment;
use GouveaTech\Http\Routing\Router;
use GouveaTech\Logging\Redaction\Redactor;
use GouveaTech\Profiler\Environment\EnvironmentGate;
use GouveaTech\Profiler\Integration\Core\ContainerInspector;
use GouveaTech\Profiler\Integration\Routing\RouteTable;
use GouveaTech\Profiler\Profile\Profile;
use GouveaTech\Profiler\Profile\ProfileRecorder;
use GouveaTech\Profiler\Redaction\Sanitizer;
use GouveaTech\Profiler\Session\SessionInspector;
use GouveaTech\Profiler\Storage\FileProfileStore;
use GouveaTech\Profiler\Storage\ProfileStoreInterface;
use Psr\Http\Message\ServerRequestInterface;
use Throwable;

/**
 * Entry point of the local profiler.
 *
 * A profiler is created once per application with {@see self::fromEnvironment()}. Outside APP_ENV=local it is
 * permanently disabled: it records nothing, creates no files, installs no PDO instrumentation, adds no header or
 * toolbar, and its pages behave as if they did not exist.
 *
 * At most one request is recorded at a time. Collectors (PDO statements, event dispatch, route middleware) only
 * write into the request that is being recorded; calls outside a recording are dropped, so nothing leaks from one
 * request into the next in long-running workers.
 */
final class Profiler
{
    private ?ProfileRecorder $current = null;
    private ?ProfileStoreInterface $store;
    private ?ContainerInspector $containerInspector = null;
    private ?RouteTable $routeTable = null;
    private ?SessionInspector $sessionInspector = null;

    private function __construct(
        private readonly bool $enabled,
        private readonly ProfilerConfig $config,
        private readonly Sanitizer $sanitizer,
        ?ProfileStoreInterface $store,
    ) {
        $this->store = $store;
    }

    /**
     * @param ProfileStoreInterface|null $store defaults to a {@see FileProfileStore} in $config->storagePath,
     *                                          created only when the profiler is enabled and first writes
     */
    public static function fromEnvironment(
        Environment $environment,
        ProfilerConfig $config,
        ?ProfileStoreInterface $store = null,
        ?Redactor $redactor = null,
    ): self {
        $enabled = EnvironmentGate::evaluate($environment)->enabled;

        return new self($enabled, $config, new Sanitizer($redactor), $enabled ? $store : null);
    }

    /** Adds container statistics (Core Container::inspect()) to every profile. */
    public function withContainer(Container $container): self
    {
        $copy = clone $this;
        $copy->containerInspector = $copy->enabled ? new ContainerInspector($container) : null;

        return $copy;
    }

    /** Adds the registered route patterns of an HTTP Router to every profile. */
    public function withRouter(Router $router): self
    {
        $copy = clone $this;
        $copy->routeTable = $copy->enabled ? new RouteTable($router) : null;

        return $copy;
    }

    /** Adds session key names (never values) to every profile. */
    public function withSession(SessionInspector $inspector): self
    {
        $copy = clone $this;
        $copy->sessionInspector = $copy->enabled ? $inspector : null;

        return $copy;
    }

    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    public function config(): ProfilerConfig
    {
        return $this->config;
    }

    public function sanitizer(): Sanitizer
    {
        return $this->sanitizer;
    }

    /** The store, or null when the profiler is disabled. */
    public function store(): ?ProfileStoreInterface
    {
        if (!$this->enabled) {
            return null;
        }

        return $this->store ??= new FileProfileStore($this->config->storagePath, $this->config->maxProfiles, $this->config->maxProfileBytes);
    }

    /**
     * True only when the profiler is enabled and the request comes from an allowed client address. Only the
     * REMOTE_ADDR server parameter is consulted; X-Forwarded-For and similar headers are ignored on purpose.
     */
    public function allows(ServerRequestInterface $request): bool
    {
        if (!$this->enabled) {
            return false;
        }
        $address = $request->getServerParams()['REMOTE_ADDR'] ?? null;
        if (!is_string($address) || filter_var($address, FILTER_VALIDATE_IP) === false) {
            return false;
        }
        $packed = inet_pton($address);
        if ($packed === false) {
            return false;
        }

        return in_array(inet_ntop($packed), $this->config->allowedClientIps, true);
    }

    /** True when the path belongs to the profiler's own pages. */
    public function isProfilerPath(string $path): bool
    {
        $prefix = $this->config->routePrefix;

        return $path === $prefix || str_starts_with($path, $prefix . '/');
    }

    /**
     * Starts recording a request. Returns false (and records nothing) when the profiler is disabled, the client
     * is not allowed, the request targets the profiler pages or another request is already being recorded.
     */
    public function begin(ServerRequestInterface $request): bool
    {
        if ($this->current !== null || !$this->allows($request) || $this->isProfilerPath($request->getUri()->getPath())) {
            return false;
        }
        $query = [];
        parse_str($request->getUri()->getQuery(), $query);
        $method = $request->getMethod();
        $this->current = new ProfileRecorder(
            bin2hex(random_bytes(16)),
            $this->sanitizer,
            preg_match('/\A[A-Z]{1,16}\z/', $method) === 1 ? $method : 'INVALID',
            $this->sanitizer->path($request->getUri()->getPath()),
            $this->sanitizer->keys(array_keys($query), 50),
            self::requestStartedAt($request),
            $this->config->maxQueries,
            $this->config->maxEvents,
        );

        return true;
    }

    public function isRecording(): bool
    {
        return $this->current !== null;
    }

    public function currentId(): ?string
    {
        return $this->current?->id;
    }

    /** Called by PDO instrumentation. The SQL is sanitized immediately; parameter values are never received. */
    public function recordQuery(#[\SensitiveParameter] string $sql, int $durationNs, int $parameterCount, ?string $errorClass = null): void
    {
        $this->current?->recordQuery($sql, $durationNs, $parameterCount, $errorClass);
    }

    public function recordEvent(object $event, int $durationNs): void
    {
        $this->current?->recordEvent(get_debug_type($event), $durationNs);
    }

    /** @param iterable<mixed> $parameterNames */
    public function recordRoute(?string $name, iterable $parameterNames): void
    {
        $this->current?->recordRoute($name, $parameterNames);
    }

    public function recordException(Throwable $exception): void
    {
        $this->current?->recordException($exception);
    }

    /**
     * Finishes the current recording and stores it. Returns the stored profile, or null when nothing was being
     * recorded or the profile could not be stored. Profiler failures never reach the application.
     */
    public function end(int $status, string $contentType = ''): ?Profile
    {
        $recorder = $this->current;
        $this->current = null;
        if ($recorder === null) {
            return null;
        }
        try {
            $routes = $this->routeTable?->inspect($this->sanitizer) ?? ['routes' => [], 'total' => 0];
            $profile = $recorder->finish(
                $status,
                $contentType,
                $routes['routes'],
                $routes['total'],
                $this->containerInspector?->inspect($this->sanitizer),
                $this->sessionInspector?->inspect($this->sanitizer),
            );
            $this->store()?->save($profile);

            return $profile;
        } catch (Throwable) {
            return null;
        }
    }

    /** Drops the current recording without storing it. */
    public function abandon(): void
    {
        $this->current = null;
    }

    private static function requestStartedAt(ServerRequestInterface $request): ?float
    {
        $value = $request->getServerParams()['REQUEST_TIME_FLOAT'] ?? null;
        if (!is_float($value) && !is_int($value)) {
            return null;
        }
        $value = (float) $value;
        $now = microtime(true);

        return $value > 0 && $value <= $now && $now - $value <= 600 ? $value : null;
    }
}
