<?php
declare(strict_types=1);

namespace RouteJet\Database\Schema;

use Closure;
use RouteJet\Database\Connection;

final class Schema
{
    public function __construct(private readonly Connection $connection) {}

    public function create(string $table, Closure $callback): void { $this->build($table, $callback, false); }
    public function table(string $table, Closure $callback): void { $this->build($table, $callback, true); }

    private function build(string $table, Closure $callback, bool $alter): void
    {
        $this->connection->quoteIdentifier($table);
        $blueprint = new Blueprint($this->connection, $table);
        $callback($blueprint);
        foreach ($blueprint->statements($alter) as $sql) {
            $this->connection->pdo()->exec($sql);
        }
    }

    public function hasTable(string $table): bool
    {
        $this->connection->quoteIdentifier($table);
        $sql = $this->connection->driver === 'sqlite'
            ? "SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = ? COLLATE NOCASE"
            : 'SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?';
        $statement = $this->connection->execute($sql, [$table]);
        try {
            return $statement->fetchColumn() !== false;
        } finally {
            $statement->closeCursor();
        }
    }

    public function dropIfExists(string $table): void
    {
        $this->connection->pdo()->exec('DROP TABLE IF EXISTS ' . $this->connection->quoteIdentifier($table));
    }

    public function dropColumn(string $table, string $column): void
    {
        $this->connection->pdo()->exec('ALTER TABLE ' . $this->connection->quoteIdentifier($table)
            . ' DROP COLUMN ' . $this->connection->quoteIdentifier($column));
    }

    public function dropIndex(string $table, string $name): void
    {
        $quotedTable = $this->connection->quoteIdentifier($table);
        $sql = 'DROP INDEX ' . $this->connection->quoteIdentifier($name);
        if ($this->connection->driver === 'sqlite') {
            $statement = $this->connection->execute("SELECT 1 FROM sqlite_master WHERE type = 'index' AND name = ? COLLATE NOCASE AND tbl_name = ? COLLATE NOCASE", [$name, $table]);
            try {
                if ($statement->fetchColumn() === false) {
                    throw new \RuntimeException('Index does not belong to the requested table.');
                }
            } finally {
                $statement->closeCursor();
            }
        }
        $this->connection->pdo()->exec($sql . ($this->connection->driver === 'mysql' ? ' ON ' . $quotedTable : ''));
    }
}
