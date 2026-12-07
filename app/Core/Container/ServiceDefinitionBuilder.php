<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Container;

use InvalidArgumentException;
use QuestionAnswer\Contracts\Container\ContainerBuilder;
use QuestionAnswer\Contracts\Container\ServiceDefinition;

/**
 * The build-time service collector handed to every module's `registerServices()`.
 *
 * It only records declarations; it never instantiates anything. Duplicate registration is
 * rejected when the second definition differs, because two modules silently disagreeing
 * about a service's class or dependencies is a defect that would otherwise be resolved by
 * whichever module happened to compile last.
 */
final class ServiceDefinitionBuilder implements ContainerBuilder
{
    /**
     * @var array<string, ServiceDefinition>
     */
    private array $definitions = [];

    /**
     * @var array<string, string>
     */
    private array $aliases = [];

    public function register(ServiceDefinition $definition): void
    {
        $existing = $this->definitions[$definition->id] ?? null;

        if ($existing !== null && $existing != $definition) {
            throw new InvalidArgumentException(sprintf(
                'Service "%s" is registered twice with different definitions.',
                $definition->id
            ));
        }

        $this->definitions[$definition->id] = $definition;
    }

    public function alias(string $alias, string $targetId): void
    {
        if ($alias === $targetId) {
            throw new InvalidArgumentException(sprintf('Service "%s" cannot alias itself.', $alias));
        }

        $this->aliases[$alias] = $targetId;
    }

    public function definitions(): array
    {
        return $this->definitions;
    }

    /**
     * @return array<string, string>
     */
    public function aliases(): array
    {
        return $this->aliases;
    }
}
