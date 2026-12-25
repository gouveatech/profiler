<?php

declare(strict_types=1);

namespace GouveaTech\Profiler\Integration\Pdo;

use GouveaTech\Profiler\Profiler;
use PDO;
use PDOStatement;
use Throwable;

/**
 * PDO statement class that times execute() and reports the statement text to the profiler.
 *
 * Installed only through {@see PdoProfiling::options()}, which returns nothing when the profiler is disabled.
 * Bound values are counted, never read: bindValue() and bindParam() only register the parameter name or
 * position. Exceptions from the driver are re-thrown unchanged after their class name is recorded.
 */
class ProfilingStatement extends PDOStatement
{
    /** @var array<string, true> */
    private array $bound = [];

    final protected function __construct(private readonly Profiler $profiler)
    {
    }

    public function bindValue(int|string $param, mixed $value, int $type = PDO::PARAM_STR): bool
    {
        $this->bound[(string) $param] = true;

        return parent::bindValue($param, $value, $type);
    }

    public function bindParam(int|string $param, mixed &$var, int $type = PDO::PARAM_STR, int $maxLength = 0, mixed $driverOptions = null): bool
    {
        $this->bound[(string) $param] = true;

        return parent::bindParam($param, $var, $type, $maxLength, $driverOptions);
    }

    /** @param array<array-key, mixed>|null $params */
    public function execute(?array $params = null): bool
    {
        $parameters = $params === null ? count($this->bound) : count($params);
        $startedAt = hrtime(true);
        try {
            $result = parent::execute($params);
        } catch (Throwable $exception) {
            $this->profiler->recordQuery($this->queryString, hrtime(true) - $startedAt, $parameters, get_debug_type($exception));

            throw $exception;
        }
        $this->profiler->recordQuery($this->queryString, hrtime(true) - $startedAt, $parameters, $result ? null : 'execute() returned false');

        return $result;
    }
}
