<?php
declare(strict_types=1);

namespace RouteJet\Database;

use Generator;

final class Query
{
    private array $columns = ['*'];
    private array $conditions = [];
    private array $values = [];
    private array $orders = [];
    private ?int $limit = null;
    private int $offset = 0;
    private readonly string $table;
    private readonly array $hiddenLookup;

    /** @param ?list<string> $fillable null permits trusted table-level writes. */
    public function __construct(
        private readonly Connection $connection,
        string $table,
        private readonly ?array $fillable = null,
        private readonly array $hidden = [],
    ) {
        $this->table = $connection->quoteIdentifier($table);
        $this->hiddenLookup = array_fill_keys(array_map('strtolower', $hidden), true);
    }

    public function select(string ...$columns): self
    {
        if ($columns === []) {
            throw new \InvalidArgumentException('Select at least one column.');
        }
        $query = clone $this;
        $query->columns = $columns === ['*'] ? ['*'] : array_map($this->connection->quoteIdentifier(...), $columns);
        return $query;
    }

    /** where('id', 1) or where('age', '>=', 18); chained conditions use AND. */
    public function where(string $column, mixed $operatorOrValue, mixed $value = null): self
    {
        $operator = func_num_args() === 2 ? '=' : $operatorOrValue;
        $value = func_num_args() === 2 ? $operatorOrValue : $value;
        if (!is_string($operator) || !in_array(strtoupper($operator), ['=', '!=', '<>', '<', '<=', '>', '>=', 'LIKE', 'NOT LIKE'], true)) {
            throw new \InvalidArgumentException('Unsupported SQL operator.');
        }
        $operator = strtoupper($operator);
        $column = $this->connection->quoteIdentifier($column);
        $query = clone $this;
        if ($value === null) {
            if (!in_array($operator, ['=', '!=', '<>'], true)) {
                throw new \InvalidArgumentException('Null only supports equality or inequality.');
            }
            $query->conditions[] = $column . ($operator === '=' ? ' IS NULL' : ' IS NOT NULL');
        } else {
            $query->conditions[] = $column . ' ' . $operator . ' ?';
            $query->values[] = $value;
        }
        return $query;
    }

    public function whereIn(string $column, array $values): self
    {
        $column = $this->connection->quoteIdentifier($column);
        if (!array_is_list($values) || count($values) > 900) {
            throw new \InvalidArgumentException('whereIn requires a list of at most 900 values.');
        }
        $query = clone $this;
        $query->conditions[] = $values === [] ? '0 = 1' : $column . ' IN (' . implode(', ', array_fill(0, count($values), '?')) . ')';
        array_push($query->values, ...$values);
        return $query;
    }

    public function orderBy(string $column, string $direction = 'ASC'): self
    {
        $direction = strtoupper($direction);
        if (!in_array($direction, ['ASC', 'DESC'], true)) {
            throw new \InvalidArgumentException('Sort direction must be ASC or DESC.');
        }
        $query = clone $this;
        $query->orders[] = $this->connection->quoteIdentifier($column) . ' ' . $direction;
        return $query;
    }

    public function limit(int $limit): self
    {
        if ($limit < 1) {
            throw new \InvalidArgumentException('Limit must be positive.');
        }
        $query = clone $this;
        $query->limit = $limit;
        return $query;
    }

    public function offset(int $offset): self
    {
        if ($offset < 0) {
            throw new \InvalidArgumentException('Offset must not be negative.');
        }
        $query = clone $this;
        $query->offset = $offset;
        return $query;
    }

    public function get(): array
    {
        return iterator_to_array($this->cursor(), false);
    }

    public function first(): ?array
    {
        foreach ($this->limit(1)->cursor() as $row) {
            return $row;
        }
        return null;
    }

    /** Close/unset the generator before issuing another query on this connection. */
    public function cursor(): Generator
    {
        if ($this->offset > 0 && $this->limit === null) {
            throw new \LogicException('Offset requires a limit.');
        }
        $sql = 'SELECT ' . implode(', ', $this->columns) . ' FROM ' . $this->table . $this->whereSql();
        if ($this->orders !== []) {
            $sql .= ' ORDER BY ' . implode(', ', $this->orders);
        }
        if ($this->limit !== null) {
            $sql .= ' LIMIT ' . $this->limit . ($this->offset > 0 ? ' OFFSET ' . $this->offset : '');
        }
        $statement = $this->connection->execute($sql, $this->values);
        try {
            while (($row = $statement->fetch()) !== false) {
                if ($this->hiddenLookup !== []) {
                    foreach ($row as $column => $value) {
                        if (isset($this->hiddenLookup[strtolower($column)])) {
                            unset($row[$column]);
                        }
                    }
                }
                yield $row;
            }
        } finally {
            $statement->closeCursor();
        }
    }

    /** Counts all filtered rows, independent of select/order/limit/offset. */
    public function count(): int
    {
        $statement = $this->connection->execute('SELECT COUNT(*) FROM ' . $this->table . $this->whereSql(), $this->values);
        try {
            return (int) $statement->fetchColumn();
        } finally {
            $statement->closeCursor();
        }
    }

    /** Returns the generated primary key as a string; table must use auto IDs. */
    public function insert(array $data): string
    {
        if ($this->conditions !== []) {
            throw new \LogicException('Insert cannot have filters.');
        }
        $this->assertPlainWrite();
        $columns = $this->writeColumns($data);
        $statement = $this->connection->execute('INSERT INTO ' . $this->table . ' (' . implode(', ', $columns)
            . ') VALUES (' . implode(', ', array_fill(0, count($data), '?')) . ')', array_values($data));
        try {
            return $this->connection->pdo()->lastInsertId();
        } finally {
            $statement->closeCursor();
        }
    }

    public function update(array $data): int
    {
        $this->assertFilteredWrite();
        $columns = $this->writeColumns($data);
        $sql = 'UPDATE ' . $this->table . ' SET ' . implode(', ', array_map(static fn (string $column): string => $column . ' = ?', $columns));
        $statement = $this->connection->execute($sql . $this->whereSql(), [...array_values($data), ...$this->values]);
        try {
            return $statement->rowCount();
        } finally {
            $statement->closeCursor();
        }
    }

    public function delete(): int
    {
        $this->assertFilteredWrite();
        $statement = $this->connection->execute('DELETE FROM ' . $this->table . $this->whereSql(), $this->values);
        try {
            return $statement->rowCount();
        } finally {
            $statement->closeCursor();
        }
    }

    private function whereSql(): string
    {
        return $this->conditions === [] ? '' : ' WHERE ' . implode(' AND ', $this->conditions);
    }

    private function writeColumns(array $data): array
    {
        if ($data === []) {
            throw new \InvalidArgumentException('Write data must not be empty.');
        }
        $columns = [];
        foreach ($data as $column => $value) {
            if (!is_string($column) || ($this->fillable !== null && !in_array($column, $this->fillable, true))) {
                throw new \InvalidArgumentException('Column is not writable by this model.');
            }
            $columns[] = $this->connection->quoteIdentifier($column);
        }
        return $columns;
    }

    private function assertPlainWrite(): void
    {
        if ($this->orders !== [] || $this->limit !== null || $this->offset !== 0 || $this->columns !== ['*']) {
            throw new \LogicException('Select, ordering, and pagination modifiers are read-only.');
        }
    }

    private function assertFilteredWrite(): void
    {
        $this->assertPlainWrite();
        if ($this->conditions === []) {
            throw new \LogicException('Update and delete require a where condition.');
        }
    }
}
