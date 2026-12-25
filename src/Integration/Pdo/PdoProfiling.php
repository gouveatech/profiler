<?php

declare(strict_types=1);

namespace GouveaTech\Profiler\Integration\Pdo;

use GouveaTech\Profiler\Profiler;
use PDO;

/**
 * PDO options that route prepared statements through {@see ProfilingStatement}.
 *
 * With gouveatech/datalayer pass them as the extra options of a ConnectionConfig:
 *
 *     ConnectionConfig::sqlite($path, PdoProfiling::options($profiler));
 *
 * The array is empty when the profiler is disabled, so production connections are created exactly as before.
 * Only prepared statements are timed; PDO::exec() and PDO::query() calls are not seen.
 */
final class PdoProfiling
{
    /** @return array<int, mixed> */
    public static function options(Profiler $profiler): array
    {
        if (!$profiler->isEnabled()) {
            return [];
        }

        return [PDO::ATTR_STATEMENT_CLASS => [ProfilingStatement::class, [$profiler]]];
    }
}
