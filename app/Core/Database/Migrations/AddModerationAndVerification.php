<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Database\Migrations;

use QuestionAnswer\Contracts\Database\Connection;

/**
 * Moderation reason, lock and editorial verification (QA-007).
 *
 * Three columns rather than a state table: a node has at most one current reason and one lock, and the
 * history of who did what is the audit trail's job (`SEC-009`), not a second copy here.
 *
 * `verification_state` gates publication: an unverified question may be drafted and edited but not
 * published, which is the editorial check `SEC-D-03` asks for.
 */
final class AddModerationAndVerification extends AbstractSchemaMigration
{
    public function version(): string
    {
        return '0023';
    }

    public function description(): string
    {
        return 'Add moderation reason, lock and verification state';
    }

    public function up(Connection $connection): void
    {
        $this->statements($connection, [
            'ALTER TABLE content_nodes ADD COLUMN moderation_reason VARCHAR(500) NULL AFTER deleted_at',
            'ALTER TABLE content_nodes ADD COLUMN locked_at DATETIME(6) NULL AFTER moderation_reason',
            "ALTER TABLE content_nodes ADD COLUMN verification_state VARCHAR(16) NOT NULL DEFAULT 'unverified' AFTER locked_at",
            "ALTER TABLE content_nodes ADD CONSTRAINT content_nodes_verification_check "
            . "CHECK (verification_state IN ('unverified', 'verified'))",
        ]);
    }

    public function down(Connection $connection): void
    {
        $this->statements($connection, [
            'ALTER TABLE content_nodes DROP CONSTRAINT content_nodes_verification_check',
            'ALTER TABLE content_nodes DROP COLUMN verification_state',
            'ALTER TABLE content_nodes DROP COLUMN locked_at',
            'ALTER TABLE content_nodes DROP COLUMN moderation_reason',
        ]);
    }
}
