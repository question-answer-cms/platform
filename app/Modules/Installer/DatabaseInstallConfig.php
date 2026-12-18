<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Installer;

use InvalidArgumentException;

/**
 * Validated database connection configuration collected during installation (INS-003).
 */
final readonly class DatabaseInstallConfig
{
    public function __construct(
        public string $host,
        public int $port,
        public string $database,
        public string $username,
        public string $password,
        public string $driver = 'mysql',
        public string $charset = 'utf8mb4',
    ) {
        if (!in_array($this->driver, ['mysql', 'mariadb'], true)) {
            throw new InvalidArgumentException('Database driver must be mysql or mariadb.');
        }

        if (trim($this->host) === '' || trim($this->database) === '' || trim($this->username) === '') {
            throw new InvalidArgumentException('Database host, database name, and username are required.');
        }

        if ($this->port < 1 || $this->port > 65535) {
            throw new InvalidArgumentException('Database port must be between 1 and 65535.');
        }
    }
}
