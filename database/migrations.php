<?php

/**
 * The migration list a fresh install and an upgrade both apply.
 *
 * Ordered by version at run time, not by position here, so appending is safe. Declaring the
 * list in one file (rather than each module discovering its own) is what lets the installer
 * and `bin/qa migrate` share exactly one sequence.
 *
 * The classes live under `app/Core/Database/Migrations/`, not `database/migrations/`: the
 * PSR-4 root maps `QuestionAnswer\` to `app/`, and `composer.json` is outside this task's
 * paths, so a class outside `app/` would be neither autoloadable nor statically analysable.
 *
 * @return list<class-string>
 */

declare(strict_types=1);

return [
    QuestionAnswer\Core\Database\Migrations\CreateUsers::class,
    QuestionAnswer\Core\Database\Migrations\CreateRoles::class,
    QuestionAnswer\Core\Database\Migrations\CreatePermissions::class,
    QuestionAnswer\Core\Database\Migrations\CreateRoleUser::class,
    QuestionAnswer\Core\Database\Migrations\CreateRolePermission::class,
    QuestionAnswer\Core\Database\Migrations\CreateContentNodes::class,
    QuestionAnswer\Core\Database\Migrations\CreateContentRevisions::class,
    QuestionAnswer\Core\Database\Migrations\CreateSessions::class,
    QuestionAnswer\Core\Database\Migrations\CreateTokens::class,
    QuestionAnswer\Core\Database\Migrations\CreateJobs::class,
    QuestionAnswer\Core\Database\Migrations\CreateAuditEvents::class,
    QuestionAnswer\Core\Database\Migrations\CreateSettings::class,
    QuestionAnswer\Core\Database\Migrations\AddContentNodesCurrentRevisionForeignKey::class,
    QuestionAnswer\Core\Database\Migrations\AddJobsTypeAndMaxAttempts::class,
    QuestionAnswer\Core\Database\Migrations\CreateRateLimits::class,
    QuestionAnswer\Core\Database\Migrations\AddSessionsIdleExpiry::class,
    QuestionAnswer\Core\Database\Migrations\AddReplyContentNodeType::class,
    QuestionAnswer\Core\Database\Migrations\CreateCsrfTokens::class,
    QuestionAnswer\Core\Database\Migrations\CreateMfaCredentials::class,
    QuestionAnswer\Core\Database\Migrations\AddQuestionTitleAndSlug::class,
    QuestionAnswer\Core\Database\Migrations\AddAnswerCount::class,
    QuestionAnswer\Core\Database\Migrations\CreateTaxonomyTables::class,
    QuestionAnswer\Core\Database\Migrations\AddModerationAndVerification::class,
    QuestionAnswer\Core\Database\Migrations\CreateVotesAndAcceptedAnswers::class,
    QuestionAnswer\Core\Database\Migrations\AddCanonicalAnswersAndCitations::class,
    QuestionAnswer\Core\Database\Migrations\CreateBookmarksAndNotifications::class,
    QuestionAnswer\Core\Database\Migrations\CreateImportRecords::class,
    QuestionAnswer\Core\Database\Migrations\AddDuplicateAndFulltext::class,
    QuestionAnswer\Core\Database\Migrations\CreateTranslationGroups::class,
];
