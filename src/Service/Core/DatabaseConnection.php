<?php

declare(strict_types=1);

namespace SmolCms\Service\Core;

use PDO;

/**
 * PDO connection with the SQLite settings the application relies on:
 * WAL for concurrent reads while the worker writes, a short busy timeout so a
 * collision fails instead of blocking a request for PDO's 60-second default,
 * NORMAL synchronous writes, and enforced foreign keys.
 */
final class DatabaseConnection extends PDO
{
    private const int BUSY_TIMEOUT_MILLISECONDS = 5000;

    /**
     * @param array<int, mixed>|null $options
     */
    public function __construct(
        string $dsn,
        ?string $username = null,
        ?string $password = null,
        ?array $options = null,
    ) {
        $options ??= [];
        $options[PDO::ATTR_TIMEOUT] ??= intdiv(self::BUSY_TIMEOUT_MILLISECONDS, 1000);
        parent::__construct($dsn, $username, $password, $options);

        if ($this->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'sqlite') {
            return;
        }

        $this->exec('PRAGMA busy_timeout = ' . self::BUSY_TIMEOUT_MILLISECONDS);
        $this->exec('PRAGMA journal_mode = WAL');
        $this->exec('PRAGMA synchronous = NORMAL');
        $this->exec('PRAGMA foreign_keys = ON');
    }
}
