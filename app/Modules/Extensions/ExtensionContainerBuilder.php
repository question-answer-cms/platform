<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Extensions;

use QuestionAnswer\Contracts\Auth\Authorizer;
use QuestionAnswer\Contracts\Container\ContainerBuilder;
use QuestionAnswer\Contracts\Container\ServiceDefinition;
use QuestionAnswer\Contracts\Http\OutboundHttpClient;
use QuestionAnswer\Contracts\Rendering\Escaper;
use QuestionAnswer\Contracts\Security\AuditLogger;
use QuestionAnswer\Contracts\Security\SecretBox;

/**
 * Build-time ContainerBuilder enforcing contract decoration and security-primitive guardrails (EXT-003).
 *
 * - Extensions may freely register their own services and decorate non-security contracts.
 * - Replacing any core security primitive (Authorizer, Escaper, OutboundHttpClient, SecretBox)
 *   requires explicit administrator confirmation for that extension + primitive pair.
 */
final class ExtensionContainerBuilder implements ContainerBuilder
{
    /** @var list<string> */
    public const SECURITY_PRIMITIVES = [
        Authorizer::class,
        Escaper::class,
        OutboundHttpClient::class,
        SecretBox::class,
    ];

    /** @var array<string, ServiceDefinition> */
    private array $definitions = [];

    /** @var array<string, string> */
    private array $aliases = [];

    /** @var array<string, true> */
    private array $coreIds = [];

    /** @var array<string, list<array{extensionId: string, definition: ServiceDefinition}>> */
    private array $decorations = [];

    private ?string $currentExtensionId = null;

    /**
     * @param array<string, list<string>> $confirmedSecurityReplacements Map of extensionId => list of confirmed primitive FQCNs.
     */
    public function __construct(
        private readonly array $confirmedSecurityReplacements = [],
        private readonly ?AuditLogger $audit = null,
        private readonly ?string $confirmingAdminId = null,
    ) {
    }

    public function beginCoreRegistration(): void
    {
        $this->currentExtensionId = null;
    }

    public function beginExtensionRegistration(string $extensionId): void
    {
        $this->currentExtensionId = $extensionId;
    }

    public function register(ServiceDefinition $definition): void
    {
        $id = $definition->id;

        if ($this->currentExtensionId === null) {
            $this->definitions[$id] = $definition;
            $this->coreIds[$id] = true;

            return;
        }

        if ($this->isSecurityPrimitive($id)) {
            $this->assertSecurityPrimitiveConfirmed($this->currentExtensionId, $id);
        }

        if (isset($this->definitions[$id])) {
            // Preserve the previous implementation under a deterministic inner ID so decorators can wrap it.
            $existing = $this->definitions[$id];
            $depth = count($this->decorations[$id] ?? []);
            $innerId = $id . '.inner.' . $depth;
            $this->definitions[$innerId] = new ServiceDefinition(
                id: $innerId,
                class: $existing->class,
                dependencies: $existing->dependencies,
                shared: $existing->shared,
                tags: $existing->tags,
            );
            $this->decorations[$id][] = [
                'extensionId' => $this->currentExtensionId,
                'definition' => $definition,
            ];
        }

        $this->definitions[$id] = $definition;
    }

    public function alias(string $alias, string $targetId): void
    {
        if ($this->currentExtensionId !== null && $this->isSecurityPrimitive($alias)) {
            $this->assertSecurityPrimitiveConfirmed($this->currentExtensionId, $alias);
        }

        $this->aliases[$alias] = $targetId;
    }

    /**
     * @return array<string, ServiceDefinition>
     */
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

    /**
     * @return array<string, list<array{extensionId: string, definition: ServiceDefinition}>>
     */
    public function decorations(): array
    {
        return $this->decorations;
    }

    public function isCoreService(string $id): bool
    {
        return isset($this->coreIds[$id]);
    }

    private function isSecurityPrimitive(string $serviceId): bool
    {
        return in_array($serviceId, self::SECURITY_PRIMITIVES, true);
    }

    /**
     * @throws RegistrationRejected
     */
    private function assertSecurityPrimitiveConfirmed(string $extensionId, string $primitiveId): void
    {
        $confirmed = $this->confirmedSecurityReplacements[$extensionId] ?? [];

        if (!in_array($primitiveId, $confirmed, true)) {
            $this->audit?->record(
                'extension.security_primitive_override',
                $this->confirmingAdminId,
                'extension',
                $extensionId,
                'denied',
                ['primitive' => $primitiveId]
            );

            throw RegistrationRejected::because(
                RegistrationRejected::REASON_SECURITY_PRIMITIVE_CONFIRMATION_REQUIRED,
                sprintf(
                    'extension "%s" cannot replace security primitive "%s" without explicit administrator confirmation',
                    $extensionId,
                    $primitiveId
                )
            );
        }

        $this->audit?->record(
            'extension.security_primitive_override',
            $this->confirmingAdminId,
            'extension',
            $extensionId,
            'success',
            ['primitive' => $primitiveId]
        );
    }
}
