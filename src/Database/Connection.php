<?php
declare(strict_types=1);

namespace RouteJet\Database;

use Closure;
use PDO;
use PDOStatement;

final class Connection
{
    private ?PDO $pdo = null;
    public readonly string $driver;

    public function __construct(#[\SensitiveParameter] private readonly array $config)
    {
        $this->driver = $config['driver'] ?? '';
        if (!in_array($this->driver, ['sqlite', 'mysql'], true)) {
            throw new \InvalidArgumentException('Database driver must be sqlite or mysql.');
        }
    }

    /** Opens the connection only when first needed. Raw PDO is for trusted SQL. */
    public function pdo(): PDO
    {
        if ($this->pdo !== null) {
            return $this->pdo;
        }
        if (!in_array($this->driver, PDO::getAvailableDrivers(), true)) {
            throw new \RuntimeException('The pdo_' . $this->driver . ' PHP extension is required.');
        }
        $options = [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_STRINGIFY_FETCHES => false,
            PDO::ATTR_PERSISTENT => false,
        ];
        if ($this->driver === 'sqlite') {
            $sqlite = $this->config['sqlite'] ?? [];
            $path = $sqlite['path'] ?? '';
            $timeout = $sqlite['busy_timeout_ms'] ?? 5000;
            if (!is_string($path) || $path === '' || str_contains($path, "\0")
                || ($path !== ':memory:' && !str_starts_with($path, '/') && !preg_match('~^[A-Za-z]:[/\\\\]~', $path))) {
                throw new \InvalidArgumentException('SQLite requires an absolute file path or :memory:.');
            }
            if (!is_int($timeout) || $timeout < 0 || $timeout > 60000 || !is_bool($sqlite['wal'] ?? false)) {
                throw new \InvalidArgumentException('Invalid SQLite timeout or WAL setting.');
            }
            $pdo = new PDO('sqlite:' . $path, null, null, $options);
            $pdo->exec('PRAGMA foreign_keys = ON');
            $pdo->exec('PRAGMA busy_timeout = ' . $timeout);
            if (($sqlite['wal'] ?? false) && $path !== ':memory:') {
                $statement = $pdo->query('PRAGMA journal_mode = WAL');
                $mode = $statement->fetchColumn();
                $statement->closeCursor();
                if ($mode !== 'wal') {
                    throw new \RuntimeException('Unable to enable SQLite WAL mode.');
                }
            }
        } else {
            $mysql = $this->config['mysql'] ?? [];
            $host = $mysql['host'] ?? '127.0.0.1';
            $port = $mysql['port'] ?? 3306;
            $database = $mysql['database'] ?? '';
            if (!is_string($host) || !preg_match('/^[a-zA-Z0-9._:\[\]-]+$/D', $host)
                || !is_int($port) || $port < 1 || $port > 65535) {
                throw new \InvalidArgumentException('Invalid MySQL host or port.');
            }
            self::identifier($database);
            if (!is_string($mysql['username'] ?? null) || !is_string($mysql['password'] ?? null)) {
                throw new \InvalidArgumentException('MySQL username and password must be strings.');
            }
            $options[PDO::ATTR_EMULATE_PREPARES] = false;
            $options[PDO::MYSQL_ATTR_MULTI_STATEMENTS] = false;
            // Cursors fetch rows incrementally instead of buffering the whole result.
            $options[PDO::MYSQL_ATTR_USE_BUFFERED_QUERY] = false;
            $ca = $mysql['ssl_ca'] ?? null;
            if ($ca !== null) {
                if (!is_string($ca) || !is_file($ca) || !is_readable($ca)) {
                    throw new \InvalidArgumentException('MySQL ssl_ca must name a readable CA file.');
                }
                $options[PDO::MYSQL_ATTR_SSL_CA] = $ca;
                $options[PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT] = true;
            }
            $pdo = new PDO("mysql:host={$host};port={$port};dbname={$database};charset=utf8mb4",
                $mysql['username'], $mysql['password'], $options);
        }
        return $this->pdo = $pdo;
    }

    public function table(string $table): Query
    {
        return new Query($this, $table);
    }

    public function quoteIdentifier(string $identifier): string
    {
        self::identifier($identifier);
        $quote = $this->driver === 'mysql' ? '`' : '"';
        return $quote . $identifier . $quote;
    }

    private static function identifier(mixed $identifier): void
    {
        if (!is_string($identifier) || strlen($identifier) > 64 || !preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $identifier)) {
            throw new \InvalidArgumentException('SQL identifiers must be simple names of at most 64 characters.');
        }
    }

    /** SQL must be developer-owned; values use positional placeholders. */
    public function execute(string $sql, #[\SensitiveParameter] array $values = []): PDOStatement
    {
        if (!array_is_list($values) || count($values) > 900) {
            throw new \InvalidArgumentException('Use a list of at most 900 bound values per query.');
        }
        // Validate before execution, including floats that cannot be represented in SQL.
        foreach ($values as $value) {
            if (!(is_scalar($value) || $value === null) || (is_float($value) && !is_finite($value))) {
                throw new \InvalidArgumentException('SQL values must be finite scalars or null.');
            }
        }
        $statement = $this->pdo()->prepare($sql);
        foreach ($values as $index => $value) {
            $type = match (true) {
                $value === null => PDO::PARAM_NULL,
                is_bool($value) => PDO::PARAM_BOOL,
                is_int($value) => PDO::PARAM_INT,
                default => PDO::PARAM_STR,
            };
            $statement->bindValue($index + 1, is_float($value) ? (string) $value : $value, $type);
        }
        $statement->execute();
        return $statement;
    }

    public function transaction(Closure $callback): mixed
    {
        $pdo = $this->pdo();
        if ($pdo->inTransaction()) {
            throw new \LogicException('Nested transactions are not supported.');
        }
        $pdo->beginTransaction();
        try {
            $result = $callback($this);
            $pdo->commit();
            return $result;
        } catch (\Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $exception;
        }
    }
}
