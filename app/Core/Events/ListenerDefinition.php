<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Events;

use InvalidArgumentException;

/**
 * Build-time declaration binding one event key to one lazy container listener.
 *
 * Higher priority values execute first; equal priorities preserve declaration
 * order when compiled by EventMapBuilder.
 */
final readonly class ListenerDefinition
{
    public function __construct(
        public string $eventKey,
        public string $serviceId,
        public int $priority = 0,
        public string $method = '__invoke',
    ) {
        if (trim($this->eventKey) === '') {
            throw new InvalidArgumentException('Event listener definition requires a non-empty event key.');
        }

        if (trim($this->serviceId) === '') {
            throw new InvalidArgumentException('Event listener definition requires a non-empty service ID.');
        }

        if (trim($this->method) === '') {
            throw new InvalidArgumentException('Event listener definition requires a non-empty method name.');
        }
    }
}
