<?php
declare(strict_types=1);

namespace RouteJet\Database\Schema;

use RouteJet\Database\Connection;

final class Blueprint
{
    private array $columns = [];
    private array $indexes = [];

    public function __construct(private readonly Connection $connection, private readonly string $table) {}

    public function id(string $name = 'id'): Column { return $this->column($name, 'id'); }
    public function string(string $name, int $length = 255): Column
    {
        if ($length < 1 || $length > 16383) {
            throw new \InvalidArgumentException('String length must be between 1 and 16383.');
        }
        return $this->column($name, 'string', $length);
    }
    public function text(string $name): Column { return $this->column($name, 'text'); }
    public function integer(string $name): Column { return $this->column($name, 'integer'); }
    public function bigInteger(string $name): Column { return $this->column($name, 'bigInteger'); }
    public function boolean(string $name): Column { return $this->column($name, 'boolean'); }
    public function timestamp(string $name): Column { return $this->column($name, 'timestamp'); }

    public function timestamps(): void
    {
        $this->timestamp('created_at')->nullable();
        $this->timestamp('updated_at')->nullable();
    }

    public function index(string|array $columns, ?string $name = null): void { $this->addIndex($columns, $name, false); }
    public function unique(string|array $columns, ?string $name = null): void { $this->addIndex($columns, $name, true); }

    private function column(string $name, string $type, int $length = 255): Column
    {
        $this->connection->quoteIdentifier($name);
        $key = strtolower($name);
        if (isset($this->columns[$key])) {
            throw new \InvalidArgumentException('Duplicate schema column: ' . $name);
        }
        return $this->columns[$key] = new Column($name, $type, $length);
    }

    private function addIndex(string|array $columns, ?string $name, bool $unique): void
    {
        $columns = is_string($columns) ? [$columns] : $columns;
        if (!array_is_list($columns) || $columns === []) {
            throw new \InvalidArgumentException('Indexes require a nonempty column list.');
        }
        foreach ($columns as $column) {
            if (!is_string($column)) {
                throw new \InvalidArgumentException('Index columns must be names.');
            }
            $this->connection->quoteIdentifier($column);
        }
        if (count(array_unique(array_map('strtolower', $columns))) !== count($columns)) {
            throw new \InvalidArgumentException('An index cannot repeat a column.');
        }
        $name ??= self::indexName($this->table, $columns, $unique);
        $this->connection->quoteIdentifier($name);
        $key = strtolower($name);
        if (isset($this->indexes[$key])) {
            throw new \InvalidArgumentException('Duplicate schema index: ' . $name);
        }
        $this->indexes[$key] = [$name, $columns, $unique];
    }

    public static function indexName(string $table, array $columns, bool $unique = false): string
    {
        return 'rj_' . ($unique ? 'unique_' : 'index_') . substr(hash('sha256', $table . "\0" . implode("\0", $columns)), 0, 24);
    }

    /** Compile everything before executing DDL so validation cannot partially change a table. */
    public function statements(bool $alter = false): array
    {
        $table = $this->connection->quoteIdentifier($this->table);
        $definitions = [];
        $indexes = $this->indexes;
        $primaryKeys = 0;
        foreach ($this->columns as $column) {
            if ($column->type === 'id') {
                if ($alter || ++$primaryKeys > 1 || $column->isNullable || $column->hasDefault) {
                    throw new \InvalidArgumentException('Use one nonnullable id without a default when creating a table.');
                }
            }
            $definitions[] = $this->definition($column);
            if ($column->isUnique || $column->isIndexed) {
                $name = self::indexName($this->table, [$column->name], $column->isUnique);
                if (isset($indexes[strtolower($name)])) {
                    throw new \InvalidArgumentException('Duplicate schema index: ' . $name);
                }
                $indexes[strtolower($name)] = [$name, [$column->name], $column->isUnique];
            }
        }
        if ((!$alter && $definitions === []) || ($alter && $definitions === [] && $indexes === [])) {
            throw new \InvalidArgumentException('Schema callback must define columns or indexes.');
        }
        $statements = $alter
            ? array_map(static fn (string $definition): string => 'ALTER TABLE ' . $table . ' ADD COLUMN ' . $definition, $definitions)
            : ['CREATE TABLE ' . $table . ' (' . implode(', ', $definitions) . ')'
                . ($this->connection->driver === 'mysql' ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4' : '')];
        foreach ($indexes as [$name, $columns, $unique]) {
            $statements[] = 'CREATE ' . ($unique ? 'UNIQUE ' : '') . 'INDEX ' . $this->connection->quoteIdentifier($name)
                . ' ON ' . $table . ' (' . implode(', ', array_map($this->connection->quoteIdentifier(...), $columns)) . ')';
        }
        return $statements;
    }

    private function definition(Column $column): string
    {
        $mysql = $this->connection->driver === 'mysql';
        $type = match ($column->type) {
            'id' => $mysql ? 'BIGINT UNSIGNED PRIMARY KEY AUTO_INCREMENT' : 'INTEGER PRIMARY KEY AUTOINCREMENT',
            'string' => 'VARCHAR(' . $column->length . ')',
            'text' => 'TEXT',
            'integer' => $mysql ? 'INT' : 'INTEGER',
            'bigInteger' => $mysql ? 'BIGINT' : 'INTEGER',
            'boolean' => $mysql ? 'TINYINT(1)' : 'INTEGER',
            'timestamp' => $mysql ? 'DATETIME' : 'TEXT',
            default => throw new \InvalidArgumentException('Unsupported schema column type.'),
        };
        $sql = $this->connection->quoteIdentifier($column->name) . ' ' . $type;
        if ($column->type !== 'id') {
            $sql .= $column->isNullable ? ' NULL' : ' NOT NULL';
        }
        if ($column->hasDefault) {
            if ($column->defaultValue === null && !$column->isNullable) {
                throw new \InvalidArgumentException('A null default requires a nullable column.');
            }
            // Portable text defaults differ between MySQL versions: reject rather than guess.
            if ($column->type === 'text') {
                throw new \InvalidArgumentException('Text defaults are not supported by the portable schema API.');
            }
            $value = $column->defaultValue;
            $sql .= ' DEFAULT ' . match (true) {
                $value === null => 'NULL',
                is_bool($value) => $value ? '1' : '0',
                is_int($value), is_float($value) => (string) $value,
                default => $this->connection->pdo()->quote($value),
            };
        }
        return $sql;
    }
}
