<?php

declare(strict_types=1);

namespace GouveaTech\Profiler\Environment;

use GouveaTech\Core\Environment\Environment;

/**
 * Decides whether the profiler may run at all.
 *
 * The only accepted value is the exact string APP_ENV=local. A missing variable, an empty value, a different
 * case, surrounding spaces, control bytes or any other environment name keeps the profiler disabled. The value is
 * read from the Core Environment, which already ignores request-derived variables such as HTTP_*.
 */
final class EnvironmentGate
{
    public const VARIABLE = 'APP_ENV';
    public const REQUIRED_VALUE = 'local';

    public static function evaluate(Environment $environment): GateDecision
    {
        if (!$environment->has(self::VARIABLE)) {
            return new GateDecision(false, 'APP_ENV is not defined.');
        }
        $value = $environment->get(self::VARIABLE);
        if ($value !== self::REQUIRED_VALUE) {
            return new GateDecision(false, 'APP_ENV is not exactly "local".');
        }

        return new GateDecision(true, 'APP_ENV is "local".');
    }
}
