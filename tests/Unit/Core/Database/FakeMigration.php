<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\Core\Database;

use Closure;
use QuestionAnswer\Contracts\Database\Connection;
use QuestionAnswer\Contracts\Database\Migration;

/**
 * A migration double whose only behaviour is what the test passes in.
 */
final class FakeMigration implements Migration
{
    /**
     * @param Closure(Connection): void|null $onUp
     * @param Closure(Connection): void|null $onDown
     */
    public function __construct(
        private readonly string $identifier,
        private readonly bool $reversible = true,
        private readonly ?Closure $onUp = null,
        private readonly ?Closure $onDown = null,
        private readonly string $label = 'test migration',
    ) {
    }

    public function version(): string
    {
        return $this->identifier;
    }

    public function description(): string
    {
        return $this->label;
    }

    public function isReversible(): bool
    {
        return $this->reversible;
    }

    public function up(Connection $connection): void
    {
        if ($this->onUp !== null) {
            ($this->onUp)($connection);
        }
    }

    public function down(Connection $connection): void
    {
        if ($this->onDown !== null) {
            ($this->onDown)($connection);
        }
    }
}
