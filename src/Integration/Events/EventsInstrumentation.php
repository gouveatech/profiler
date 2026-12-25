<?php

declare(strict_types=1);

namespace GouveaTech\Profiler\Integration\Events;

use GouveaTech\Events\Contract\DispatchInstrumentationInterface;
use GouveaTech\Profiler\Profiler;

/**
 * Records dispatched events through the public gouveatech/events instrumentation contract:
 *
 *     new InstrumentedEventDispatcher($dispatcher, new EventsInstrumentation($profiler));
 *
 * Only the event class name and the dispatch duration are kept; event payloads are never read.
 * Requires gouveatech/events, which is an optional dependency.
 */
final class EventsInstrumentation implements DispatchInstrumentationInterface
{
    public function __construct(private readonly Profiler $profiler)
    {
    }

    public function dispatchCompleted(object $event, int $durationNanoseconds): void
    {
        $this->profiler->recordEvent($event, $durationNanoseconds);
    }
}
