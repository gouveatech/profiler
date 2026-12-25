<?php

declare(strict_types=1);

namespace GouveaTech\Profiler\Exception;

/** Raised when a ProfilerConfig value is missing, malformed or outside its safe range. */
final class InvalidProfilerConfigurationException extends ProfilerException
{
}
