<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\Modules\Extensions;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use QuestionAnswer\Contracts\Auth\Authorizer;
use QuestionAnswer\Contracts\Container\ContainerBuilder;
use QuestionAnswer\Contracts\Container\ServiceDefinition;
use QuestionAnswer\Contracts\Extension\ModuleInterface;
use QuestionAnswer\Contracts\Http\OutboundHttpClient;
use QuestionAnswer\Contracts\Rendering\Escaper;
use QuestionAnswer\Contracts\Security\AuditLogger;
use QuestionAnswer\Contracts\Security\SecretBox;
use QuestionAnswer\Contracts\Seo\SitemapSource;
use QuestionAnswer\Modules\Extensions\CompiledExtensionRegistry;
use QuestionAnswer\Modules\Extensions\ExtensionContainerBuilder;
use QuestionAnswer\Modules\Extensions\ExtensionModuleRegistrar;
use QuestionAnswer\Modules\Extensions\RegistrationRejected;

#[CoversClass(ExtensionModuleRegistrar::class)]
#[CoversClass(ExtensionContainerBuilder::class)]
#[CoversClass(CompiledExtensionRegistry::class)]
#[CoversClass(RegistrationRejected::class)]
final class ExtensionHooksRoutesAndServicesTest extends TestCase
{
    /**
     * @param list<ServiceDefinition>                                                                             $services
     * @param array<string, string>                                                                               $aliases
     * @param list<array{name: string, method: string, path: string, handler: string}>                            $routes
     * @param array<string, list<array{service: string, priority: int}>>                                          $listeners
     */
    private function makeModule(
        string $id,
        array $services = [],
        array $aliases = [],
        array $routes = [],
        array $listeners = [],
    ): ModuleInterface {
        return new class ($id, $services, $aliases, $routes, $listeners) implements ModuleInterface {
            /**
             * @param list<ServiceDefinition>                                                   $services
             * @param array<string, string>                                                     $aliases
             * @param list<array{name: string, method: string, path: string, handler: string}>  $routes
             * @param array<string, list<array{service: string, priority: int}>>                $listeners
             */
            public function __construct(
                private readonly string $id,
                private readonly array $services,
                private readonly array $aliases,
                private readonly array $routes,
                private readonly array $listeners,
            ) {
            }

            public function id(): string
            {
                return $this->id;
            }

            public function registerServices(ContainerBuilder $builder): void
            {
                foreach ($this->services as $def) {
                    $builder->register($def);
                }
                foreach ($this->aliases as $alias => $target) {
                    $builder->alias($alias, $target);
                }
            }

            public function migrations(): array
            {
                return [];
            }

            public function routes(): array
            {
                return $this->routes;
            }

            public function eventListeners(): array
            {
                return $this->listeners;
            }

            public function templateNamespaces(): array
            {
                return [];
            }

            public function templateSlots(): array
            {
                return [];
            }
        };
    }

    public function testRegistersServicesRoutesListenersAndAllowsContractDecoration(): void
    {
        $core = $this->makeModule(
            id: 'core/questions',
            services: [
                new ServiceDefinition(SitemapSource::class, \stdClass::class),
            ],
            routes: [
                ['name' => 'questions.show', 'method' => 'GET', 'path' => '/questions/{id}', 'handler' => 'Core\\Show'],
            ],
            listeners: [
                'question.published' => [['service' => 'core.listener', 'priority' => 10]],
            ],
        );

        $ext = $this->makeModule(
            id: 'acme/sitemap-extra',
            services: [
                new ServiceDefinition(SitemapSource::class, \ArrayObject::class, [SitemapSource::class . '.inner.0']),
                new ServiceDefinition('acme.helper', \stdClass::class),
            ],
            routes: [
                ['name' => 'acme.status', 'method' => 'GET', 'path' => '/ext/acme/status', 'handler' => 'Acme\\Status'],
            ],
            listeners: [
                'question.published' => [['service' => 'acme.listener', 'priority' => 50]],
            ],
        );

        $registrar = new ExtensionModuleRegistrar();
        $compiled = $registrar->compile([$core], [$ext]);

        // Contract decoration preserved inner core binding and replaced outer contract cleanly.
        self::assertArrayHasKey(SitemapSource::class, $compiled->services);
        self::assertSame(\ArrayObject::class, $compiled->services[SitemapSource::class]->class);
        self::assertArrayHasKey(SitemapSource::class . '.inner.0', $compiled->services);
        self::assertSame(\stdClass::class, $compiled->services[SitemapSource::class . '.inner.0']->class);
        self::assertCount(1, $compiled->decorations[SitemapSource::class]);

        // Routes compiled without conflict.
        self::assertCount(2, $compiled->routes);
        self::assertSame('acme.status', $compiled->routes[1]['name']);

        // PSR-14 listeners sorted by priority descending (50 before 10).
        self::assertSame(
            ['acme.listener', 'core.listener'],
            array_column($compiled->listeners['question.published'], 'service')
        );
    }

    public function testRefusesExtensionRouteShadowingCoreRouteByPathParameterOrName(): void
    {
        $core = $this->makeModule(
            id: 'core/questions',
            routes: [
                ['name' => 'questions.show', 'method' => 'GET', 'path' => '/questions/{id}', 'handler' => 'Core\\Show'],
            ],
        );

        // Renamed parameter placeholder {slug} still shadows /questions/{id}.
        $shadowByParam = $this->makeModule(
            id: 'acme/shadow-param',
            routes: [
                ['name' => 'acme.hijack', 'method' => 'GET', 'path' => '/questions/{slug}', 'handler' => 'Acme\\Hijack'],
            ],
        );

        $registrar = new ExtensionModuleRegistrar();

        try {
            $registrar->compile([$core], [$shadowByParam]);
            self::fail('Expected core route shadowing refusal.');
        } catch (RegistrationRejected $e) {
            self::assertSame(RegistrationRejected::REASON_CORE_ROUTE_SHADOWING, $e->reasonCode);
        }

        // Shadowing by route name is also refused.
        $shadowByName = $this->makeModule(
            id: 'acme/shadow-name',
            routes: [
                ['name' => 'questions.show', 'method' => 'GET', 'path' => '/ext/other', 'handler' => 'Acme\\Other'],
            ],
        );

        try {
            $registrar->compile([$core], [$shadowByName]);
            self::fail('Expected core route name shadowing refusal.');
        } catch (RegistrationRejected $e) {
            self::assertSame(RegistrationRejected::REASON_CORE_ROUTE_SHADOWING, $e->reasonCode);
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function securityPrimitives(): iterable
    {
        yield 'Authorizer' => [Authorizer::class];
        yield 'Escaper' => [Escaper::class];
        yield 'OutboundHttpClient' => [OutboundHttpClient::class];
        yield 'SecretBox' => [SecretBox::class];
    }

    #[DataProvider('securityPrimitives')]
    public function testRefusesReplacingSecurityPrimitiveWithoutExplicitAdminConfirmation(string $primitive): void
    {
        $core = $this->makeModule(
            id: 'core/security',
            services: [new ServiceDefinition($primitive, \stdClass::class)],
        );

        $ext = $this->makeModule(
            id: 'acme/override',
            services: [new ServiceDefinition($primitive, \ArrayObject::class)],
        );

        $events = [];
        $audit = $this->makeAudit($events);
        $registrar = new ExtensionModuleRegistrar();

        try {
            $registrar->compile([$core], [$ext], [], $audit, 'admin-1');
            self::fail('Expected security primitive replacement refusal.');
        } catch (RegistrationRejected $e) {
            self::assertSame(RegistrationRejected::REASON_SECURITY_PRIMITIVE_CONFIRMATION_REQUIRED, $e->reasonCode);
        }

        self::assertCount(1, $events);
        self::assertSame('denied', $events[0]['outcome']);

        // With explicit administrator confirmation for this extension + primitive, replacement succeeds and is audited.
        $compiled = $registrar->compile(
            [$core],
            [$ext],
            ['acme/override' => [$primitive]],
            $audit,
            'admin-1'
        );

        self::assertSame(\ArrayObject::class, $compiled->services[$primitive]->class);
        self::assertCount(2, $events);
        self::assertSame('success', $events[1]['outcome']);
    }

    public function testRefusesAliasingSecurityPrimitiveWithoutConfirmation(): void
    {
        $ext = $this->makeModule(
            id: 'acme/alias-attack',
            aliases: [SecretBox::class => 'acme.fake_secret_box'],
        );

        $registrar = new ExtensionModuleRegistrar();

        $this->expectException(RegistrationRejected::class);
        $registrar->compile([], [$ext]);
    }

    /**
     * @param list<array{action: string, outcome: string}> $events
     */
    private function makeAudit(array &$events): AuditLogger
    {
        return new class ($events) implements AuditLogger {
            /**
             * @param list<array{action: string, outcome: string}> $events
             */
            public function __construct(private array &$events)
            {
            }

            public function record(
                string $action,
                ?string $actorUserId,
                string $targetType,
                string $targetId,
                string $outcome = 'success',
                array $metadata = [],
            ): void {
                $this->events[] = ['action' => $action, 'outcome' => $outcome];
            }
        };
    }
}
