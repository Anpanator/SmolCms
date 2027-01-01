<?php

declare(strict_types=1);

namespace SmolCms\Service\Core;

use PDO;
use Pdo\Sqlite;
use SensitiveParameter;
use SmolCms\Service\DB\SqlHelper;

/**
 * SQLite connection with the settings the application relies on:
 * WAL for concurrent reads while the worker writes, a short busy timeout so a
 * collision fails instead of blocking a request for PDO's 60-second default,
 * NORMAL synchronous writes, enforced foreign keys, and the Unicode case
 * folding function used by partial text search. Write transactions begin
 * IMMEDIATE so the write lock is taken before the first read instead of
 * upgrading a read snapshot later, which WAL rejects immediately when another
 * connection has committed in the meantime.
 */
final class DatabaseConnection extends Sqlite
{
    private const int BUSY_TIMEOUT_MILLISECONDS = 5000;

    /**
     * @param array<int, mixed>|null $options
     */
    public function __construct(
        string $dsn,
        ?string $username = null,
        #[SensitiveParameter] ?string $password = null,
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
        SqlHelper::registerSqliteFunctions($this);
    }

    /**
     * Starts an SQLite write transaction immediately. A deferred transaction that
     * reads first and writes later fails with "database is locked" when another
     * connection commits in between; the busy timeout does not retry that upgrade.
     * An already open transaction is delegated to PDO, which rejects nesting.
     */
    public function beginTransaction(): bool
    {
        if ($this->inTransaction() || $this->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'sqlite') {
            return parent::beginTransaction();
        }

        return $this->exec('BEGIN IMMEDIATE') !== false;
    }
}
