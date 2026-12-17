<?php

declare(strict_types=1);

namespace QuestionAnswer\Extensions\SampleBadges;

use QuestionAnswer\Contracts\Container\ContainerBuilder;
use QuestionAnswer\Contracts\Container\ServiceDefinition;
use QuestionAnswer\Contracts\Extension\ModuleInterface;

/**
 * Reference extension entrypoint demonstrating routes, lazy PSR-14 listeners,
 * template slots, migrations, and translated strings using only public Contracts.
 */
final class SampleBadgesModule implements ModuleInterface
{
    public const EXTENSION_ID = 'qa-cms/sample-badges';
    public const EVENT_ANSWER_ACCEPTED = 'QuestionAnswer\\Contracts\\Events\\AnswerAccepted';
    public const SLOT_QUESTION_SIDEBAR = 'question.sidebar.badges';

    public function id(): string
    {
        return self::EXTENSION_ID;
    }

    public function registerServices(ContainerBuilder $builder): void
    {
        $builder->register(new ServiceDefinition(
            id: BadgeCatalog::class,
            class: BadgeCatalog::class,
            shared: true,
        ));

        $builder->register(new ServiceDefinition(
            id: BadgeController::class,
            class: BadgeController::class,
            dependencies: [BadgeCatalog::class],
            shared: true,
        ));

        $builder->register(new ServiceDefinition(
            id: AnswerAcceptedBadgeListener::class,
            class: AnswerAcceptedBadgeListener::class,
            shared: true,
            tags: ['event.listener'],
        ));
    }

    public function routes(): array
    {
        return [
            [
                'name' => 'sample-badges.index',
                'method' => 'GET',
                'path' => '/badges',
                'handler' => BadgeController::class . '::index',
                'group' => 'public',
                'queryBudget' => 1,
                'cacheable' => true,
            ],
        ];
    }

    public function eventListeners(): array
    {
        return [
            self::EVENT_ANSWER_ACCEPTED => [
                [
                    'service' => AnswerAcceptedBadgeListener::class,
                    'priority' => 10,
                ],
            ],
        ];
    }

    public function templateNamespaces(): array
    {
        return [
            'sample-badges' => dirname(__DIR__) . '/views',
        ];
    }

    public function templateSlots(): array
    {
        return [
            self::SLOT_QUESTION_SIDEBAR => [
                [
                    'template' => '@sample-badges/badge-pill.php',
                    'priority' => 10,
                ],
            ],
        ];
    }

    public function migrations(): array
    {
        return [
            CreateSampleBadgesTable::class,
        ];
    }
}
