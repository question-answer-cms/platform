<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Events;

/**
 * Contract for events whose propagation may be stopped by a listener.
 *
 * Mirrors PSR-14 StoppableEventInterface without requiring a runtime vendor
 * package (ADR 0004 D10 / Resolved decision 5). When isPropagationStopped()
 * returns true, CompiledEventDispatcher stops immediately without constructing
 * or invoking any remaining listeners.
 */
interface StoppableEvent
{
    /**
     * Report whether further listeners must be skipped for this event.
     */
    public function isPropagationStopped(): bool;
}
