<?php

declare(strict_types=1);

namespace GouveaTech\Profiler\Exception;

/** Raised when a profile cannot be written or read safely. The message never contains profile data. */
final class ProfileStorageException extends ProfilerException
{
}
