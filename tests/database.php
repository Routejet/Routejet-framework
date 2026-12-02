<?php
declare(strict_types=1);

require dirname(__DIR__) . '/autoload.php';

use RouteJet\Database\Connection;
use RouteJet\Database\Database;
use RouteJet\Database\Model;

$driver = $argv[1] ?? 'sqlite';
if (!in_array($driver, ['sqlite', 'mysql'], true)) {
    throw new InvalidArgumentException('Usage: php tests/database.php sqlite|mysql [project-config.php]');
}
if ($driver === 'mysql') {
    $config = require ($argv[2] ?? dirname(__DIR__) . '/config.php');
    $settings = $config['database'];
    $settings['driver'] = 'mysql';
} else {
    $settings = ['driver' => 'sqlite', 'sqlite' => ['path' => ':memory:']];
}
$connection = new Connection($settings);
$pdo = $connection->pdo();
$table = 'rj_users_' . bin2hex(random_bytes(6));
$quoted = $connection->quoteIdentifier($table);
$idDefinition = $driver === 'mysql' ? 'BIGINT PRIMARY KEY AUTO_INCREMENT' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
$engine = $driver === 'mysql' ? ' ENGINE=InnoDB' : '';
$pdo->exec("CREATE TEMPORARY TABLE {$quoted} (
    id {$idDefinition}, name VARCHAR(255) NOT NULL, email VARCHAR(255) UNIQUE NOT NULL,
    active INTEGER NOT NULL DEFAULT 1, score DOUBLE, note VARCHAR(255),
    password_hash VARCHAR(255), role VARCHAR(32) NOT NULL DEFAULT 'member'
){$engine}");

final class TestDatabaseUser extends Model
{
    protected array $fillable = ['name', 'email', 'active', 'score', 'note', 'password_hash'];
    public function __construct(Connection $connection, string $table)
    {
        $this->table = $table;
        parent::__construct($connection);
    }
}
final class ReadOnlyDatabaseUser extends Model
{
    public function __construct(Connection $connection, string $table)
    {
        $this->table = $table;
        parent::__construct($connection);
    }
}

$checks = 0;
function dbSame(mixed $expected, mixed $actual): void
{
    global $checks;
    ++$checks;
    if ($expected !== $actual) {
        throw new RuntimeException('Expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
}
function dbReject(string $exceptionClass, Closure $callback): void
{
    try {
        $callback();
    } catch (Throwable $e) {
        dbSame(true, $e instanceof $exceptionClass);
        return;
    }
    throw new RuntimeException('Expected rejection: ' . $exceptionClass);
}

$users = new TestDatabaseUser($connection, $table);
$first = $users->create(['name' => 'Alice', 'email' => 'alice@example.test', 'active' => true, 'score' => 3.5, 'password_hash' => 'not-public']);
$second = $users->create(['name' => 'Bob', 'email' => 'bob@example.test', 'active' => false, 'note' => null]);
dbSame(true, is_string($first));
dbSame(true, $first !== $second);
dbSame(2, $users->query()->count());
dbSame('Alice', $users->find($first)['name']);
dbSame(false, array_key_exists('password_hash', $users->find($first)));
dbSame(false, array_key_exists('PASSWORD_HASH', $users->query()->select('PASSWORD_HASH')->where('id', $first)->first()));
dbSame(3.5, (float) $users->find($first)['score']);
dbSame(null, $users->find($second)['note']);
dbSame(null, $users->find('99999999'));
dbSame(1, $users->query()->where('active', true)->count());
dbSame(1, $users->query()->where('score', '>=', 3)->count());
dbSame(2, $users->query()->where('note', null)->count());
dbSame(0, $users->query()->where('note', '!=', null)->count());
dbSame(['Bob'], array_column($users->query()->select('name')->orderBy('id', 'desc')->limit(1)->get(), 'name'));
dbSame(['Bob'], array_column($users->query()->orderBy('id')->limit(1)->offset(1)->get(), 'name'));
dbSame(2, $users->query()->limit(1)->offset(1)->count());
dbSame(2, $users->query()->whereIn('id', [$first, $second])->count());
dbSame(0, $users->query()->whereIn('id', [])->count());
$base = $users->query()->where('active', true);
dbSame(0, $base->where('name', 'Bob')->count());
dbSame(1, $base->count());

$attack = "x' OR 1=1; DROP TABLE users; --";
$injected = $users->create(['name' => $attack, 'email' => 'attack@example.test']);
dbSame(1, $users->query()->where('name', $attack)->count());
dbSame(0, $users->query()->where('name', "' OR 1=1 --")->count());
dbSame(1, $users->query()->whereIn('name', ["' OR 1=1 --", 'Alice'])->count());
dbReject(InvalidArgumentException::class, fn () => $users->find('1 OR 1=1'));
dbReject(InvalidArgumentException::class, fn () => $users->update('1foo', ['name' => 'changed']));
dbReject(InvalidArgumentException::class, fn () => $users->delete('1; DELETE FROM users'));
dbReject(InvalidArgumentException::class, fn () => $users->find('9223372036854775808'));
dbSame('Alice', $users->find('000' . $first)['name']);
dbSame(3, $users->query()->count());
dbSame(1, $users->update($injected, ['name' => "updated', role='admin"]));
dbSame('member', $users->find($injected)['role']);
dbSame("updated', role='admin", $users->find($injected)['name']);
$unicode = $users->create(['name' => 'RouteJet 🚀', 'email' => 'unicode@example.test']);
dbSame('RouteJet 🚀', $users->find($unicode)['name']);

dbReject(InvalidArgumentException::class, fn () => $users->create(['name' => 'Eve', 'email' => 'eve@example.test', 'role' => 'admin']));
dbReject(InvalidArgumentException::class, fn () => $users->update($first, ['role' => 'admin']));
dbReject(InvalidArgumentException::class, fn () => $users->query()->where('id', $first)->update(['role' => 'admin']));
dbReject(InvalidArgumentException::class, fn () => (new ReadOnlyDatabaseUser($connection, $table))->create(['name' => 'blocked']));
dbSame(4, $users->query()->count());
dbReject(LogicException::class, fn () => $users->query()->update(['name' => 'all']));
dbReject(LogicException::class, fn () => $users->query()->delete());
dbReject(LogicException::class, fn () => $users->query()->where('id', $first)->limit(1)->delete());
dbReject(LogicException::class, fn () => $users->query()->where('id', $first)->orderBy('id')->update(['name' => 'changed']));
dbReject(LogicException::class, fn () => $users->query()->where('id', $first)->insert(['name' => 'no']));
dbReject(LogicException::class, fn () => $users->query()->offset(1)->get());
dbReject(InvalidArgumentException::class, fn () => $users->query()->limit(0));
dbReject(InvalidArgumentException::class, fn () => $users->query()->offset(-1));
dbReject(InvalidArgumentException::class, fn () => $users->create([]));
dbReject(InvalidArgumentException::class, fn () => $users->update($first, []));

foreach (["users; DROP TABLE users", 'users.name', 'users`', 'users"', 'name DESC', '*', 'name--'] as $identifier) {
    dbReject(InvalidArgumentException::class, fn () => $connection->table($identifier));
    dbReject(InvalidArgumentException::class, fn () => $users->query()->where($identifier, 1));
    dbReject(InvalidArgumentException::class, fn () => $users->query()->orderBy($identifier));
    dbReject(InvalidArgumentException::class, fn () => $connection->table($table)->insert([$identifier => 'value']));
}
dbReject(InvalidArgumentException::class, fn () => $users->query()->select('name, role'));
dbReject(InvalidArgumentException::class, fn () => $users->query()->orderBy('id', 'DESC; DROP TABLE users'));
dbReject(InvalidArgumentException::class, fn () => $users->query()->where('id', '= 1 OR 1=1 --', 1));
dbReject(InvalidArgumentException::class, fn () => $users->query()->where('id', '>', null));
dbReject(InvalidArgumentException::class, fn () => $users->query()->where('name', ['not' => 'scalar'])->get());
dbReject(InvalidArgumentException::class, fn () => $users->query()->where('score', INF)->get());
dbReject(InvalidArgumentException::class, fn () => $users->query()->where('score', NAN)->get());
dbReject(InvalidArgumentException::class, fn () => $users->query()->whereIn('id', ['key' => 1]));
dbReject(InvalidArgumentException::class, fn () => $users->query()->whereIn('id', range(1, 901)));
dbReject(InvalidArgumentException::class, fn () => $connection->execute('SELECT ?', ['named' => 1]));

dbReject(PDOException::class, fn () => $users->create(['name' => 'duplicate', 'email' => 'alice@example.test']));
dbReject(RuntimeException::class, fn () => $connection->transaction(function () use ($users): void {
    $users->create(['name' => 'rolled back', 'email' => 'rollback@example.test']);
    throw new RuntimeException('Rollback test.');
}));
dbSame(0, $users->query()->where('email', 'rollback@example.test')->count());
$committed = $connection->transaction(fn () => $users->create(['name' => 'committed', 'email' => 'commit@example.test']));
dbSame('committed', $users->find($committed)['name']);
dbReject(LogicException::class, fn () => $connection->transaction(fn () => $connection->transaction(fn () => null)));
dbSame(false, $pdo->inTransaction());

$cursor = $users->query()->orderBy('id')->cursor();
dbSame('Alice', $cursor->current()['name']);
unset($cursor);
dbSame(5, $users->query()->count());
dbSame(1, $users->delete($injected));
dbSame(null, $users->find($injected));
dbSame(0, $users->query()->whereIn('id', [])->delete());
dbSame(4, $users->query()->count());

if ($driver === 'sqlite') {
    dbSame(1, (int) $pdo->query('PRAGMA foreign_keys')->fetchColumn());
    dbSame(5000, (int) $pdo->query('PRAGMA busy_timeout')->fetchColumn());
    $foreignTable = $connection->quoteIdentifier('rj_child_' . bin2hex(random_bytes(4)));
    $pdo->exec("CREATE TEMPORARY TABLE {$foreignTable} (user_id INTEGER REFERENCES {$quoted}(id))");
    dbReject(PDOException::class, fn () => $connection->execute("INSERT INTO {$foreignTable} (user_id) VALUES (?)", [9999999]));
    $file = tempnam(sys_get_temp_dir(), 'routejet-sqlite-');
    if ($file === false) {
        throw new RuntimeException('Cannot create SQLite test file.');
    }
    try {
        $disk = new Connection(['driver' => 'sqlite', 'sqlite' => ['path' => $file, 'wal' => true]]);
        dbSame('wal', $disk->pdo()->query('PRAGMA journal_mode')->fetchColumn());
        unset($disk);
    } finally {
        foreach ([$file, $file . '-wal', $file . '-shm'] as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }
    }
    Database::configure($settings);
    dbSame(true, Database::connection() === Database::connection());
} else {
    dbSame(false, (bool) $pdo->getAttribute(PDO::ATTR_EMULATE_PREPARES));
    dbSame('utf8mb4', $pdo->query('SELECT @@character_set_connection')->fetchColumn());
    dbReject(PDOException::class, fn () => $connection->execute('SELECT 1; SELECT 2'));
}

dbReject(InvalidArgumentException::class, fn () => new Connection(['driver' => 'pgsql']));
dbReject(InvalidArgumentException::class, fn () => (new Connection(['driver' => 'sqlite', 'sqlite' => ['path' => 'relative.sqlite']]))->pdo());
if (in_array('mysql', PDO::getAvailableDrivers(), true)) {
    dbReject(InvalidArgumentException::class, fn () => (new Connection(['driver' => 'mysql', 'mysql' => ['host' => 'localhost;dbname=other']]))->pdo());
}
$mysql = new Connection(['driver' => 'mysql']);
dbSame('`users`', $mysql->quoteIdentifier('users')); // No MySQL connection required.

echo "Passed {$checks} database checks ({$driver}; isolated temporary tables).\n";
