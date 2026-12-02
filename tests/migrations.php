<?php
declare(strict_types=1);

require dirname(__DIR__) . '/autoload.php';

use RouteJet\Database\Connection;
use RouteJet\Database\Migrations\MigrationCreator;
use RouteJet\Database\Migrations\Migrator;
use RouteJet\Database\Schema\Blueprint;
use RouteJet\Database\Schema\Schema;

$driver = $argv[1] ?? 'sqlite';
if (!in_array($driver, ['sqlite', 'mysql'], true)) {
    throw new InvalidArgumentException('Usage: php tests/migrations.php sqlite|mysql [project-config.php]');
}
$token = bin2hex(random_bytes(6));
$root = sys_get_temp_dir() . '/routejet-migrations-' . $token;
mkdir($root, 0700);
mkdir($root . '/migrations', 0700);
mkdir($root . '/cli', 0700);
mkdir($root . '/locks', 0700);
$checks = 0;
$admin = null;
$scratch = null;
function migrationSame(mixed $expected, mixed $actual): void
{
    global $checks;
    ++$checks;
    if ($expected !== $actual) {
        throw new RuntimeException('Expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
}
function migrationReject(string $class, Closure $callback): void
{
    try { $callback(); } catch (Throwable $e) {
        migrationSame(true, $e instanceof $class);
        return;
    }
    throw new RuntimeException('Expected rejection: ' . $class);
}
function migrationFile(string $path, string $up, string $down): void
{
    file_put_contents($path, "<?php\nuse RouteJet\\Database\\Migrations\\Migration;\nuse RouteJet\\Database\\Schema\\Schema;\nuse RouteJet\\Database\\Schema\\Blueprint;\nreturn new class extends Migration {\npublic function up(Schema \$schema): void { {$up} }\npublic function down(Schema \$schema): void { {$down} }\n};\n");
}
function migrationCli(array $arguments, bool $success = true): string
{
    $process = proc_open([PHP_BINARY, dirname(__DIR__) . '/bin/routejet', ...$arguments],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, null, ['bypass_shell' => true]);
    if (!is_resource($process)) { throw new RuntimeException('Cannot start CLI test.'); }
    fclose($pipes[0]);
    $out = stream_get_contents($pipes[1]);
    $error = stream_get_contents($pipes[2]);
    fclose($pipes[1]); fclose($pipes[2]);
    $code = proc_close($process);
    if ($success && $code !== 0) { throw new RuntimeException('CLI failed: ' . $error); }
    migrationSame($success, $code === 0);
    return $out . $error;
}

try {
    if ($driver === 'mysql') {
        $config = require ($argv[2] ?? dirname(__DIR__) . '/config.php');
        $settings = $config['database'];
        $settings['driver'] = 'mysql';
        $admin = new Connection($settings);
        $database = 'rj_migrate_' . $token;
        $admin->pdo()->exec('CREATE DATABASE ' . $admin->quoteIdentifier($database) . ' CHARACTER SET utf8mb4');
        $scratch = $database; // Cleanup only after successful creation of our unique database.
        $settings['mysql']['database'] = $database;
    } else {
        $settings = ['driver' => 'sqlite', 'sqlite' => ['path' => ':memory:']];
    }
    $connection = new Connection($settings);
    $schema = new Schema($connection);
    $directory = $root . '/migrations';
    $first = '2026_12_02_000001_create_widgets_table';
    $second = '2026_12_02_000002_add_description';
    migrationFile($directory . '/' . $first . '.php', <<<'PHP'
$schema->create('widgets', static function (Blueprint $table): void {
    $table->id();
    $table->string('name')->unique();
    $table->boolean('active')->default(true);
    $table->integer('quantity')->default(0);
    $table->string('tag')->default("safe'; DROP TABLE widgets; --");
    $table->text('note')->nullable();
    $table->timestamps();
    $table->index('active', 'widgets_active_index');
});
PHP, '$schema->dropIfExists(\'widgets\');');
    $migrator = new Migrator($connection, $directory);
    migrationSame(false, $schema->hasTable('routejet_migrations'));
    migrationSame('pending', $migrator->status()[0]['status']);
    migrationSame(false, $schema->hasTable('routejet_migrations')); // Status does not create history.
    migrationSame([$first], $migrator->migrate());
    migrationSame([], $migrator->migrate());
    migrationSame('applied', $migrator->status()[0]['status']);
    migrationSame(1, $migrator->status()[0]['batch']);
    $connection->table('widgets')->insert(['name' => "data' OR 1=1 --"]);
    $row = $connection->table('widgets')->first();
    migrationSame(1, (int) $row['active']);
    migrationSame(0, (int) $row['quantity']);
    migrationSame("safe'; DROP TABLE widgets; --", $row['tag']);
    migrationSame(null, $row['created_at']);
    migrationReject(PDOException::class, fn () => $connection->table('widgets')->insert(['name' => "data' OR 1=1 --"]));

    migrationFile($directory . '/' . $second . '.php',
        '$schema->table(\'widgets\', static function (Blueprint $table): void { $table->string(\'description\')->nullable(); });',
        '$schema->dropColumn(\'widgets\', \'description\');');
    migrationSame([$second], $migrator->migrate());
    migrationSame(2, $migrator->status()[1]['batch']);
    migrationSame(null, $connection->table('widgets')->first()['description']);
    migrationSame([$second], $migrator->rollback());
    migrationSame(1, $connection->table('widgets')->count());
    migrationReject(PDOException::class, fn () => $connection->execute('SELECT description FROM widgets'));
    migrationSame([$second], $migrator->migrate());

    $original = file_get_contents($directory . '/' . $first . '.php');
    file_put_contents($directory . '/' . $first . '.php', $original . "\n// Changed after applying.\n");
    migrationSame('changed', $migrator->status()[0]['status']);
    migrationReject(RuntimeException::class, fn () => $migrator->migrate());
    migrationReject(RuntimeException::class, fn () => $migrator->rollback());
    unlink($directory . '/' . $first . '.php');
    migrationSame('missing', $migrator->status()[0]['status']);
    migrationReject(RuntimeException::class, fn () => $migrator->migrate());
    file_put_contents($directory . '/' . $first . '.php', $original);
    migrationSame([$second], $migrator->rollback());
    migrationSame([$first], $migrator->rollback());
    migrationSame(false, $schema->hasTable('widgets'));
    migrationSame([], $migrator->rollback());
    migrationSame([$first, $second], $migrator->migrate());
    migrationSame([$second, $first], $migrator->rollback()); // Reverse ordering within one batch.

    $failed = '2026_12_02_000003_failure';
    migrationFile($directory . '/' . $failed . '.php',
        '$schema->create(\'damaged\', static function (Blueprint $table): void { $table->id(); }); throw new RuntimeException(\'Intentional migration failure.\');',
        '$schema->dropIfExists(\'damaged\');');
    migrationReject(RuntimeException::class, fn () => $migrator->migrate());
    if ($driver === 'sqlite') {
        migrationSame(false, $schema->hasTable('widgets'));
        migrationSame(false, $schema->hasTable('damaged'));
        migrationSame(['pending', 'pending', 'pending'], array_column($migrator->status(), 'status'));
    } else {
        migrationSame(true, $schema->hasTable('damaged'));
        migrationSame('failed', $migrator->status()[2]['status']);
        migrationReject(RuntimeException::class, fn () => $migrator->migrate());
        migrationReject(RuntimeException::class, fn () => $migrator->rollback());
        // Deliberately reconcile only our failed test objects, not application data.
        $schema->dropIfExists('damaged');
        $connection->table('routejet_migrations')->where('migration', $failed)->delete();
        $migrator->rollback();
    }
    unlink($directory . '/' . $failed . '.php');
    migrationSame([$first, $second], $migrator->migrate());
    migrationSame([$second, $first], $migrator->rollback()); // Lock released after failure.

    file_put_contents($directory . '/bad.php', '<?php return null;');
    migrationReject(RuntimeException::class, fn () => $migrator->migrate());
    unlink($directory . '/bad.php');
    migrationFile($directory . '/2026_12_02_000004_wrong_type.php', '', '');
    file_put_contents($directory . '/2026_12_02_000004_wrong_type.php', '<?php return new stdClass();');
    migrationReject(RuntimeException::class, fn () => $migrator->migrate());
    unlink($directory . '/2026_12_02_000004_wrong_type.php');

    $rollbackFailure = '2026_12_02_000005_rollback_failure';
    migrationFile($directory . '/' . $rollbackFailure . '.php',
        '$schema->create(\'rollback_problem\', static function (Blueprint $table): void { $table->id(); });',
        '$schema->dropIfExists(\'rollback_problem\'); throw new RuntimeException(\'Intentional down failure.\');');
    $migrator->migrate();
    migrationReject(RuntimeException::class, fn () => $migrator->rollback());
    migrationSame($driver === 'sqlite', $schema->hasTable('rollback_problem'));
    migrationSame($driver === 'sqlite' ? 'applied' : 'failed', $migrator->status()[2]['status']);
    $schema->dropIfExists('rollback_problem');
    $connection->table('routejet_migrations')->where('migration', $rollbackFailure)->delete();
    unlink($directory . '/' . $rollbackFailure . '.php');
    migrationSame([$second, $first], $migrator->rollback());

    foreach (['bad; DROP TABLE widgets', '../outside', 'bad name'] as $name) {
        migrationReject(InvalidArgumentException::class, fn () => $schema->create($name, static fn (Blueprint $table) => $table->id()));
        migrationReject(InvalidArgumentException::class, fn () => (new MigrationCreator())->create($directory, $name));
    }
    migrationReject(InvalidArgumentException::class, fn () => $schema->create('bad_columns', static function (Blueprint $table): void {
        $table->id(); $table->string('name; DROP TABLE widgets');
    }));
    migrationSame(false, $schema->hasTable('bad_columns'));
    migrationReject(InvalidArgumentException::class, fn () => $schema->create('bad_ids', static function (Blueprint $table): void {
        $table->id(); $table->id('other');
    }));
    migrationSame(false, $schema->hasTable('bad_ids'));
    migrationReject(InvalidArgumentException::class, fn () => $schema->create('duplicate_index', static function (Blueprint $table): void {
        $table->id(); $table->index(['id', 'ID']);
    }));
    migrationReject(InvalidArgumentException::class, fn () => $schema->create('duplicate_columns', static function (Blueprint $table): void {
        $table->string('name'); $table->string('NAME');
    }));
    migrationReject(InvalidArgumentException::class, fn () => $schema->create('bad_defaults', static function (Blueprint $table): void {
        $table->string('name')->default(null);
    }));

    $schema->create('indexed', static function (Blueprint $table): void { $table->id(); $table->string('name'); $table->index('name', 'indexed_name'); });
    $schema->create('other_index_table', static function (Blueprint $table): void { $table->id(); });
    migrationReject(RuntimeException::class, fn () => $schema->dropIndex('other_index_table', 'indexed_name'));
    $schema->dropIndex('indexed', 'indexed_name');
    $schema->dropColumn('indexed', 'name');
    $schema->dropIfExists('indexed');
    $schema->dropIfExists('other_index_table');
    migrationSame(false, $schema->hasTable('indexed'));

    // Prove a second process/connection cannot migrate concurrently.
    if ($driver === 'sqlite') {
        $lockSettings = ['driver' => 'sqlite', 'sqlite' => ['path' => $root . '/lock.sqlite', 'busy_timeout_ms' => 0]];
        $owner = new Connection($lockSettings);
        $other = new Connection($lockSettings);
        $owner->pdo()->exec('BEGIN IMMEDIATE');
        try { migrationReject(PDOException::class, fn () => (new Migrator($other, $root . '/locks'))->migrate()); }
        finally { $owner->pdo()->exec('ROLLBACK'); }
        migrationSame([], (new Migrator($other, $root . '/locks'))->migrate());
        unset($owner, $other);
    } else {
        $other = new Connection($settings);
        $lock = 'routejet:' . substr(hash('sha256', $scratch . ':routejet_migrations'), 0, 48);
        $statement = $connection->execute('SELECT GET_LOCK(?, 0)', [$lock]);
        migrationSame(1, (int) $statement->fetchColumn()); $statement->closeCursor();
        try { migrationReject(RuntimeException::class, fn () => (new Migrator($other, $directory))->migrate()); }
        finally { $connection->execute('SELECT RELEASE_LOCK(?)', [$lock])->closeCursor(); }
        unset($other);
    }

    $cliSettings = $settings;
    if ($driver === 'sqlite') { $cliSettings['sqlite']['path'] = $root . '/cli.sqlite'; }
    file_put_contents($root . '/config.php', '<?php return ' . var_export(['database' => $cliSettings], true) . ';');
    $pathFlag = '--path=' . $root . '/cli';
    $configFlag = '--config=' . $root . '/config.php';
    migrationCli(['make:migration', 'create_cli_items_table', $pathFlag]);
    migrationCli(['make:migration', 'create_cli_items_table', $pathFlag], false);
    migrationSame(true, str_contains(migrationCli(['migrate:status', $pathFlag, $configFlag]), 'pending'));
    migrationSame(true, str_contains(migrationCli(['migrate', $pathFlag, $configFlag]), 'Migrated:'));
    migrationSame(true, str_contains(migrationCli(['migrate', $pathFlag, $configFlag]), 'Nothing to migrate.'));
    migrationSame(true, str_contains(migrationCli(['migrate:status', $pathFlag, $configFlag]), 'applied'));
    migrationSame(true, str_contains(migrationCli(['migrate:rollback', $pathFlag, $configFlag]), 'Rolled back:'));
    migrationSame(true, str_contains(migrationCli(['migrate:rollback', $pathFlag, $configFlag]), 'Nothing to roll back.'));
    migrationCli(['migrate', '--unexpected'], false);
    migrationCli(['make:migration', '../outside', $pathFlag], false);

    echo "Passed {$checks} migration checks ({$driver}; isolated database).\n";
} finally {
    if ($scratch !== null && preg_match('/^rj_migrate_[a-f0-9]{12}$/D', $scratch)) {
        $admin->pdo()->exec('DROP DATABASE ' . $admin->quoteIdentifier($scratch));
    }
    unset($migrator, $schema, $connection);
    // Only flat directories and files created under this unique test root are removed.
    foreach (['migrations', 'cli', 'locks'] as $subdirectory) {
        foreach (glob($root . '/' . $subdirectory . '/*') ?: [] as $file) { unlink($file); }
        rmdir($root . '/' . $subdirectory);
    }
    foreach (glob($root . '/*') ?: [] as $file) { unlink($file); }
    rmdir($root);
}
