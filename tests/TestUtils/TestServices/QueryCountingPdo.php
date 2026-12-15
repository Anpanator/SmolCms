<?php

declare(strict_types=1);

namespace SmolCms\TestUtils\TestServices;

use PDOStatement;
use Pdo\Sqlite;

/**
 * SQLite connection that records every prepared statement, so tests can assert
 * how many session and user queries a request performs.
 */
final class QueryCountingPdo extends Sqlite
{
    /** @var list<string> */
    private array $queries = [];

    /**
     * @param array<int, mixed>|null $options
     */
    public function __construct(
        string $dsn,
        ?string $username = null,
        ?string $password = null,
        ?array $options = null,
    ) {
        parent::__construct($dsn, $username, $password, $options);
    }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        $this->queries[] = $query;
        return parent::prepare($query, $options);
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        $this->queries[] = $query;
        return parent::query($query, $fetchMode, ...$fetchModeArgs);
    }

    public function exec(string $statement): int|false
    {
        $this->queries[] = $statement;
        return parent::exec($statement);
    }

    public function resetQueries(): void
    {
        $this->queries = [];
    }

    /** @return list<string> */
    public function getQueries(): array
    {
        return $this->queries;
    }

    public function countQueries(string $pattern): int
    {
        $count = 0;
        foreach ($this->queries as $query) {
            if (preg_match($pattern, $query) === 1) {
                $count++;
            }
        }

        return $count;
    }
}
