<?php
declare(strict_types=1);

namespace RouteJet\Database;

abstract class Model
{
    protected string $table;
    protected string $primaryKey = 'id';
    protected array $fillable = [];
    protected array $hidden = ['password', 'password_hash', 'remember_token'];
    private readonly Connection $connection;

    public function __construct(?Connection $connection = null)
    {
        $this->connection = $connection ?? Database::connection();
    }

    public function query(): Query
    {
        return new Query($this->connection, $this->table, $this->fillable, $this->hidden);
    }

    public function find(int|string $id): ?array
    {
        return $this->query()->where($this->primaryKey, $this->key($id))->first();
    }

    public function create(array $data): string
    {
        return $this->query()->insert($data);
    }

    public function update(int|string $id, array $data): int
    {
        return $this->query()->where($this->primaryKey, $this->key($id))->update($data);
    }

    public function delete(int|string $id): int
    {
        return $this->query()->where($this->primaryKey, $this->key($id))->delete();
    }

    /** Initial models use nonnegative integer primary keys, including numeric URL strings. */
    private function key(int|string $id): int
    {
        if (is_int($id)) {
            if ($id < 0) {
                throw new \InvalidArgumentException('Model IDs must be nonnegative integers.');
            }
            return $id;
        }
        if (!preg_match('/^[0-9]+$/D', $id)) {
            throw new \InvalidArgumentException('Model IDs must be nonnegative integers.');
        }
        $id = ltrim($id, '0');
        $maximum = (string) PHP_INT_MAX;
        if (strlen($id) > strlen($maximum) || (strlen($id) === strlen($maximum) && strcmp($id, $maximum) > 0)) {
            throw new \InvalidArgumentException('Model ID exceeds the supported integer range.');
        }
        return $id === '' ? 0 : (int) $id;
    }
}
