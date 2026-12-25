<?php

declare(strict_types=1);

namespace GouveaTech\Profiler\Environment;

/** Outcome of the environment check. The reason is for the developer console only and is never sent to clients. */
final class GateDecision
{
    public function __construct(
        public readonly bool $enabled,
        public readonly string $reason,
    ) {
    }
}
