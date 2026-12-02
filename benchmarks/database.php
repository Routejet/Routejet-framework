<?php
declare(strict_types=1);

require dirname(__DIR__) . '/autoload.php';

use RouteJet\Database\Connection;
use RouteJet\Database\Model;

$iterations = (int) ($argv[1] ?? 10000);
if ($iterations < 1) {
    throw new InvalidArgumentException('Iterations must be positive.');
}
$connection = new Connection(['driver' => 'sqlite', 'sqlite' => ['path' => ':memory:']]);
$pdo = $connection->pdo();
$pdo->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT, email TEXT)');
$connection->transaction(function (Connection $connection): void {
    for ($i = 1; $i <= 1000; ++$i) {
        $connection->table('users')->insert(['id' => $i, 'name' => 'User ' . $i, 'email' => 'user' . $i . '@example.test']);
    }
});
final class BenchmarkUser extends Model
{
    protected string $table = 'users';
}
$users = new BenchmarkUser($connection);
$cases = [
    'PDO prepare/bind/fetch' => static function () use ($pdo): void {
        $statement = $pdo->prepare('SELECT * FROM users WHERE id = ? LIMIT 1');
        $statement->bindValue(1, 500, PDO::PARAM_INT);
        $statement->execute();
        $statement->fetch();
        $statement->closeCursor();
    },
    'Model find' => static function () use ($users): void { $users->find(500); },
];
echo 'SQLite memory lookup microbenchmark; NOT HTTP/FPM throughput. PHP ' . PHP_VERSION . "\n";
foreach ($cases as $name => $callback) {
    for ($i = 0; $i < 1000; ++$i) {
        $callback();
    }
    $start = hrtime(true);
    for ($i = 0; $i < $iterations; ++$i) {
        $callback();
    }
    printf("%-24s %.2f microseconds/lookup\n", $name, (hrtime(true) - $start) / $iterations / 1000);
}
printf("Process-wide PHP peak allocated memory: %.2f MiB\n", memory_get_peak_usage(true) / 1048576);
