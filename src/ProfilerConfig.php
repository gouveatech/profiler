<?php

declare(strict_types=1);

namespace GouveaTech\Profiler;

use GouveaTech\Profiler\Exception\InvalidProfilerConfigurationException;

/**
 * Immutable, validated profiler settings.
 *
 * The configuration never enables the profiler by itself: {@see Profiler::fromEnvironment()} only activates it
 * when the environment is exactly APP_ENV=local, and every request must also come from an allowed client address.
 */
final class ProfilerConfig
{
    public const DEFAULT_ROUTE_PREFIX = '/_profiler';

    /** @var list<string> */
    public readonly array $allowedClientIps;

    /**
     * @param string       $storagePath      absolute directory that holds the redacted JSON profiles
     * @param string       $routePrefix      path of the diagnostic pages, for example "/_profiler"
     * @param array<mixed> $allowedClientIps exact client addresses (REMOTE_ADDR) allowed to be profiled and to
     *                                       read the pages; forwarded headers are never consulted
     * @param int          $maxProfiles      profiles kept on disk; the oldest are removed first
     * @param int          $maxQueries       SQL statements recorded per request; the rest are only counted
     * @param int          $maxEvents        events recorded per request; the rest are only counted
     * @param int          $maxProfileBytes  upper bound of one stored profile, in bytes
     * @param bool         $injectToolbar    add the diagnostic bar to complete HTML responses
     * @param int          $maxToolbarBodyBytes HTML responses larger than this are left untouched
     */
    public function __construct(
        public readonly string $storagePath,
        public readonly string $routePrefix = self::DEFAULT_ROUTE_PREFIX,
        array $allowedClientIps = ['127.0.0.1', '::1'],
        public readonly int $maxProfiles = 50,
        public readonly int $maxQueries = 500,
        public readonly int $maxEvents = 500,
        public readonly int $maxProfileBytes = 1_048_576,
        public readonly bool $injectToolbar = true,
        public readonly int $maxToolbarBodyBytes = 5_242_880,
    ) {
        self::assertStoragePath($storagePath);
        if (preg_match('#\A(?:/[a-z0-9_][a-z0-9_-]{0,63}){1,4}\z#', $routePrefix) !== 1) {
            throw new InvalidProfilerConfigurationException(
                'The profiler route prefix must be one to four lower-case path segments, for example "/_profiler".',
            );
        }
        $ips = [];
        foreach ($allowedClientIps as $ip) {
            if (!is_string($ip) || filter_var($ip, FILTER_VALIDATE_IP) === false) {
                throw new InvalidProfilerConfigurationException('Every allowed client address must be a valid IP address.');
            }
            $ips[] = (string) inet_ntop((string) inet_pton($ip));
        }
        if ($ips === []) {
            throw new InvalidProfilerConfigurationException('At least one allowed client address is required.');
        }
        $this->allowedClientIps = array_values(array_unique($ips));
        self::assertRange('maxProfiles', $maxProfiles, 1, 1000);
        self::assertRange('maxQueries', $maxQueries, 1, 10_000);
        self::assertRange('maxEvents', $maxEvents, 1, 10_000);
        self::assertRange('maxProfileBytes', $maxProfileBytes, 16_384, 16_777_216);
        self::assertRange('maxToolbarBodyBytes', $maxToolbarBodyBytes, 1_024, 67_108_864);
    }

    private static function assertStoragePath(string $path): void
    {
        if ($path === '' || str_contains($path, "\0") || strlen($path) > 1024) {
            throw new InvalidProfilerConfigurationException('The profiler storage path must be a non-empty absolute directory path.');
        }
        $absolute = str_starts_with($path, '/')
            || preg_match('#\A[A-Za-z]:[\\\\/]#', $path) === 1
            || str_starts_with($path, '\\\\');
        if (!$absolute) {
            throw new InvalidProfilerConfigurationException('The profiler storage path must be absolute.');
        }
        if (preg_match('#(?:\A|[\\\\/])\.\.(?:[\\\\/]|\z)#', $path) === 1) {
            throw new InvalidProfilerConfigurationException('The profiler storage path must not contain ".." segments.');
        }
        if (preg_match('#\A[a-z][a-z0-9+.-]*://#i', $path) === 1) {
            throw new InvalidProfilerConfigurationException('The profiler storage path must be a local directory, not a stream URL.');
        }
    }

    private static function assertRange(string $name, int $value, int $min, int $max): void
    {
        if ($value < $min || $value > $max) {
            throw new InvalidProfilerConfigurationException(sprintf('%s must be between %d and %d.', $name, $min, $max));
        }
    }
}
