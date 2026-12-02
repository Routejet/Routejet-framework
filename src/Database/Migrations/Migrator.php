<?php
declare(strict_types=1);

namespace RouteJet\Database\Migrations;

use Closure;
use RouteJet\Database\Connection;
use RouteJet\Database\Schema\Schema;

final class Migrator
{
    public function __construct(
        private readonly Connection $connection,
        private readonly string $directory,
        private readonly string $repository = 'routejet_migrations',
    ) {
        $connection->quoteIdentifier($repository);
    }

    /** @return list<string> Names applied in this batch. */
    public function migrate(): array
    {
        return $this->locked(function (): array {
            $files = $this->files();
            $this->ensureRepository();
            $history = $this->history();
            $this->assertClean($files, $history);
            $batch = $history === [] ? 1 : max(array_column($history, 'batch')) + 1;
            $pending = [];
            foreach ($files as $name => $file) {
                if (!isset($history[$name])) {
                    $pending[$name] = [$file, $this->load($file['path'])];
                }
            }
            $schema = new Schema($this->connection);
            foreach ($pending as $name => [$file, $migration]) {
                $this->connection->table($this->repository)->insert([
                    'migration' => $name, 'checksum' => $file['checksum'], 'batch' => $batch, 'status' => 'running',
                ]);
                try {
                    $migration->up($schema);
                    $this->connection->table($this->repository)->where('migration', $name)->update(['status' => 'applied']);
                } catch (\Throwable $exception) {
                    $this->connection->table($this->repository)->where('migration', $name)->update(['status' => 'failed']);
                    throw new \RuntimeException('Migration failed: ' . $name . '. ' . $exception->getMessage(), 0, $exception);
                }
            }
            return array_keys($pending);
        });
    }

    /** Rolls back the most recent batch, in reverse filename order. */
    public function rollback(): array
    {
        return $this->locked(function (): array {
            if (!(new Schema($this->connection))->hasTable($this->repository)) {
                return [];
            }
            $files = $this->files();
            $history = $this->history();
            $this->assertClean($files, $history);
            if ($history === []) {
                return [];
            }
            $batch = max(array_column($history, 'batch'));
            $latest = array_filter($history, static fn (array $row): bool => $row['batch'] === $batch);
            krsort($latest, SORT_STRING);
            $migrations = [];
            foreach ($latest as $name => $row) {
                $migrations[$name] = $this->load($files[$name]['path']);
            }
            $schema = new Schema($this->connection);
            foreach ($migrations as $name => $migration) {
                $this->connection->table($this->repository)->where('migration', $name)->update(['status' => 'rolling_back']);
                try {
                    $migration->down($schema);
                    $this->connection->table($this->repository)->where('migration', $name)->delete();
                } catch (\Throwable $exception) {
                    $this->connection->table($this->repository)->where('migration', $name)->update(['status' => 'failed']);
                    throw new \RuntimeException('Rollback failed: ' . $name . '. ' . $exception->getMessage(), 0, $exception);
                }
            }
            return array_keys($migrations);
        });
    }

    public function status(): array
    {
        $files = $this->files();
        $history = (new Schema($this->connection))->hasTable($this->repository) ? $this->history() : [];
        $result = [];
        foreach ($files as $name => $file) {
            $row = $history[$name] ?? null;
            $state = $row === null ? 'pending' : ($row['checksum'] === $file['checksum'] ? $row['status'] : 'changed');
            $result[$name] = ['migration' => $name, 'status' => $state, 'batch' => $row['batch'] ?? null];
        }
        foreach ($history as $name => $row) {
            if (!isset($files[$name])) {
                $result[$name] = ['migration' => $name, 'status' => 'missing', 'batch' => $row['batch']];
            }
        }
        ksort($result, SORT_STRING);
        return array_values($result);
    }

    private function ensureRepository(): void
    {
        $sql = 'CREATE TABLE IF NOT EXISTS ' . $this->connection->quoteIdentifier($this->repository)
            . ' (migration VARCHAR(190) PRIMARY KEY, checksum CHAR(64) NOT NULL, batch INTEGER NOT NULL, status VARCHAR(20) NOT NULL)';
        if ($this->connection->driver === 'mysql') {
            $sql .= ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4';
        }
        $this->connection->pdo()->exec($sql);
    }

    private function history(): array
    {
        $history = [];
        foreach ($this->connection->table($this->repository)->get() as $row) {
            $row['batch'] = (int) $row['batch'];
            $history[$row['migration']] = $row;
        }
        return $history;
    }

    private function files(): array
    {
        if (!is_dir($this->directory) || !is_readable($this->directory)) {
            throw new \RuntimeException('Migrations directory must exist and be readable.');
        }
        $files = [];
        foreach (glob($this->directory . '/*.php') ?: [] as $path) {
            $name = basename($path, '.php');
            if (strlen($name) > 190 || !preg_match('/^\d{4}_\d{2}_\d{2}_\d{6}(?:_\d{6})?_[a-z][a-z0-9_]*$/D', $name)
                || is_link($path) || !is_file($path)) {
                throw new \RuntimeException('Invalid migration file: ' . basename($path));
            }
            $checksum = hash_file('sha256', $path);
            if ($checksum === false) {
                throw new \RuntimeException('Cannot read migration: ' . $name);
            }
            $files[$name] = ['path' => $path, 'checksum' => $checksum];
        }
        ksort($files, SORT_STRING);
        return $files;
    }

    private function assertClean(array $files, array $history): void
    {
        foreach ($history as $name => $row) {
            if ($row['status'] !== 'applied') {
                throw new \RuntimeException('Unfinished migration: ' . $name . '. Inspect the schema and history before retrying; MySQL DDL may already be committed.');
            }
            if (!isset($files[$name]) || $files[$name]['checksum'] !== $row['checksum']) {
                throw new \RuntimeException('Applied migration is missing or changed: ' . $name . '. Restore the original file and add a new migration for changes.');
            }
        }
    }

    private function load(string $path): Migration
    {
        $migration = (static fn (string $file): mixed => require $file)($path);
        if (!$migration instanceof Migration) {
            throw new \RuntimeException('Migration file must return an instance of Migration: ' . basename($path));
        }
        return $migration;
    }

    private function locked(Closure $callback): array
    {
        $pdo = $this->connection->pdo();
        if ($pdo->inTransaction()) {
            throw new \LogicException('Run migrations outside an existing transaction.');
        }
        if ($this->connection->driver === 'sqlite') {
            // SQLite serializes writers across checkouts/processes using the database lock.
            $pdo->exec('BEGIN IMMEDIATE');
            try {
                $result = $callback();
                $pdo->exec('COMMIT');
                return $result;
            } catch (\Throwable $exception) {
                if ($pdo->inTransaction()) {
                    $pdo->exec('ROLLBACK');
                }
                throw $exception;
            }
        }
        $statement = $pdo->query('SELECT DATABASE()');
        $database = $statement->fetchColumn();
        $statement->closeCursor();
        $lock = 'routejet:' . substr(hash('sha256', $database . ':' . $this->repository), 0, 48);
        $statement = $this->connection->execute('SELECT GET_LOCK(?, 0)', [$lock]);
        $acquired = (int) $statement->fetchColumn() === 1;
        $statement->closeCursor();
        if (!$acquired) {
            throw new \RuntimeException('Another migration runner holds the database migration lock.');
        }
        try {
            return $callback();
        } finally {
            $statement = $this->connection->execute('SELECT RELEASE_LOCK(?)', [$lock]);
            $statement->closeCursor();
        }
    }
}
