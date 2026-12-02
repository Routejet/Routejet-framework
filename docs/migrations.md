# Migrations

Write each migration once using RouteJet's schema builder. The active `database.driver` in `config.php` chooses SQLite or MySQL automatically; there is no SQL driver switch inside your migration.

Migrations are explicit CLI/deployment work. The HTTP bootstrap never scans migration files, checks schema versions, or changes database tables during a request.

## First run

An initial migration for the example User model is included in `database/migrations/`:

```sh
php bin/routejet migrate:status
php bin/routejet migrate
```

The configured database must be available. SQLite can create its configured file when the parent directory exists and is writable. MySQL needs an existing database and a deployment account with the schema privileges required by your migrations. The runner creates its own `routejet_migrations` history table, then applies pending files in filename order. Running `migrate` again skips files already applied.

If you already created a `users` table manually, reconcile that schema before applying the included create migration; it deliberately fails rather than silently treating an existing table as equivalent.

## Create a migration

```sh
php bin/routejet make:migration create_posts_table
```

Names matching `create_NAME_table` automatically receive a create/drop scaffold. A custom migration name can specify its table explicitly:

```sh
php bin/routejet make:migration initial_posts --create=posts
```

Other names receive empty `up()` and `down()` methods for you to fill in:

```sh
php bin/routejet make:migration add_bio_to_users
```

Files use UTC timestamps with microseconds and a lowercase descriptive name. Creation never connects to the database or overwrites an existing migration with the same descriptive name.

## Define the schema

The migration file returns an anonymous class:

```php
<?php
declare(strict_types=1);

use RouteJet\Database\Migrations\Migration;
use RouteJet\Database\Schema\Blueprint;
use RouteJet\Database\Schema\Schema;

return new class extends Migration {
    public function up(Schema $schema): void
    {
        $schema->create('posts', static function (Blueprint $table): void {
            $table->id();
            $table->string('title');
            $table->text('body')->nullable();
            $table->boolean('published')->default(false);
            $table->integer('views')->default(0);
            $table->timestamps();
            $table->index('published', 'posts_published_index');
        });
    }

    public function down(Schema $schema): void
    {
        $schema->dropIfExists('posts');
    }
};
```

Supported column helpers:

| Helper | MySQL | SQLite |
|---|---|---|
| `id()` | Unsigned BIGINT auto-increment primary key | INTEGER auto-increment primary key |
| `string('name', 255)` | VARCHAR | VARCHAR with SQLite text affinity |
| `text('body')` | TEXT | TEXT |
| `integer('count')` | INT | INTEGER |
| `bigInteger('count')` | BIGINT | INTEGER |
| `boolean('active')` | TINYINT(1) | INTEGER |
| `timestamp('created_at')` | DATETIME | TEXT |
| `timestamps()` | Two nullable DATETIME columns | Two nullable TEXT columns |

`timestamps()` creates `created_at` and `updated_at`; it does not populate them automatically. Store dates in a consistent format/timezone in application code. SQLite and MySQL have different type/range enforcement: the builder translates supported schema syntax, not all engine semantics. Validate lengths, boolean values, numeric ranges, and date values in the application.

Column modifiers are `nullable()`, `default($scalar)`, `unique()`, and `index()`. A null default requires a nullable column. Text defaults and arbitrary SQL default expressions are not supported. String defaults are quoted by PDO, not interpolated as SQL expressions. Column/table/index identifiers are validated and quoted. Index and column duplicates are rejected before executing DDL.

Table-level `index('column', 'index_name')` and `unique(['column_a', 'column_b'], 'unique_name')` also support explicit names. Omitting the name generates a stable hashed name via `Blueprint::indexName($table, $columns, $unique)`. Engine-specific index-size and row-size limits still apply.

## Add or remove a column

For an additive migration:

```php
public function up(Schema $schema): void
{
    $schema->table('users', static function (Blueprint $table): void {
        $table->string('bio', 500)->nullable();
    });
}

public function down(Schema $schema): void
{
    $schema->dropColumn('users', 'bio');
}
```

`table()` adds columns and/or indexes; it does not modify existing column types. An ID/auto-increment column can only be declared when creating a table. Add nullable columns or suitable defaults when existing rows need values. SQLite cannot drop some columns that participate in indexes or constraints; remove the relevant named index first where supported:

```php
$schema->dropIndex('posts', 'posts_published_index');
```

`dropColumn()` requires a SQLite version supporting DROP COLUMN (3.35+). Foreign keys, column renames/type changes, table rebuilds, and model-to-schema diff generation are not part of this initial migration API. Unsupported operations are not guessed. Use a reviewed, driver-specific migration through trusted database tooling if you need features outside the portable subset.

## Status and rollback

```sh
php bin/routejet migrate:status
php bin/routejet migrate:rollback
```

Each `migrate` invocation assigns one batch number to its pending migrations. Rollback calls `down()` for the latest batch in reverse filename order and removes those history rows. A subsequent `migrate` can apply them again. Rollback executes your code and can delete data; write and review `down()` carefully before using it on a real database.

History stores a SHA-256 checksum for each file. Applied files must remain present and unchanged. Add a new migration for later changes; editing an applied file or removing it blocks further migration/rollback until the original source is restored. Status reports `pending`, `applied`, `changed`, `missing`, and unfinished/failed states.

## Failures and concurrent runners

SQLite runs a complete migrate/rollback batch in a BEGIN IMMEDIATE transaction, using its database writer lock. On failure, database changes and history updates from that batch roll back together. Another runner waits according to the configured busy timeout, then fails if it cannot obtain the lock.

MySQL schema statements implicitly commit, so the runner uses a database-scoped advisory lock and records `running`/`rolling_back` before each operation. Completed migrations are marked `applied`. An exception records `failed`; a process interruption can leave an unfinished state. The runner stops and refuses further migrate/rollback commands while an unfinished migration remains. It does not pretend MySQL DDL was undone or automatically retry partially applied schema changes.

If this happens, inspect `migrate:status`, the original migration, and the real schema. Repair/reconcile the schema deliberately, then reconcile that migration's history row using trusted administration tooling. Do not merely delete a failed history row and rerun blindly; some changes may already exist. No automatic repair command is included because it cannot infer which DDL or data changes completed safely.

Migration files are trusted executable project code. They should only declare the returned migration at load time and perform database changes inside `up()`/`down()`. Do not change transaction state manually, start nested transactions, or release migration locks from a migration. External side effects such as files or network calls cannot be undone by database rollback.

## Configuration and containers

The normal commands use the single root `config.php` and `database/migrations/`. Optional CLI-only overrides are available for deployment/testing:

```sh
php bin/routejet migrate --config=/absolute/path/project-config.php
php bin/routejet migrate --path=/absolute/path/migrations
```

`--path` is also available on creation, status, and rollback. `--config` is available on migrate/status/rollback and must return a project-style `['database' => ...]` array. These paths are trusted local CLI input and are never accepted through HTTP.

For the Compose SQLite volume, execute migrations inside the PHP container so they target container data:

```sh
docker compose exec --user www-data php php bin/routejet migrate
```

The example command runs as the FPM worker user so a newly created SQLite file remains writable by requests. Do not run a host CLI migration and assume it changed the separate named volume. Deployment credentials may need DDL privileges; ordinary request-time application credentials should have only the data privileges they need.

## Verify

```sh
php tests/migrations.php
php tests/migrations.php mysql /absolute/path/test-config.php
```

The SQLite suite uses isolated databases. The MySQL suite requires CREATE/DROP DATABASE privileges and creates a uniquely named scratch database, then deletes only that database during cleanup. It does not migrate or roll back the configured application's tables. Tests cover generated files, driver translation, CLI commands, idempotency, batch order, failure recovery boundaries, checksums, identifier/default injection attempts, and concurrent-runner locks.

References: [MySQL implicit DDL commits](https://dev.mysql.com/doc/refman/8.4/en/implicit-commit.html), [SQLite ALTER TABLE](https://www.sqlite.org/lang_altertable.html).
