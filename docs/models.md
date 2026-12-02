# Models and databases

RouteJet has a small PDO layer for SQLite and MySQL. Models describe a table and its writable fields. Reads return plain arrays, with no model hydration, relationship loading, reflection, or schema discovery. No external PHP packages are required; enable PDO and the `pdo_sqlite` or `pdo_mysql` extension for your selected database.

## Configure the database

Edit `database` in the root `config.php`. The included file contains both connection settings; `driver` selects one:

```php
'database' => [
    'driver' => 'sqlite',
    'sqlite' => [
        'path' => __DIR__ . '/var/database/routejet.sqlite',
        'busy_timeout_ms' => 5000,
        'wal' => true,
    ],
    'mysql' => [
        'host' => '127.0.0.1',
        'port' => 3306,
        'database' => 'routejet',
        'username' => 'routejet',
        'password' => '',
        'ssl_ca' => null,
    ],
],
```

SQLite requires an absolute file path (or `:memory:` for isolated tests). The parent directory must already exist and be writable by the PHP user, including for journal/WAL sidecar files. Data stays outside `public/` and is ignored by Git. Foreign keys are enabled. The busy timeout is configurable from 0 to 60000 milliseconds; writes can wait up to this timeout when another writer holds a lock. WAL is enabled for the configured local file; SQLite still allows only one writer at a time. Use local storage for WAL databases.

For MySQL, set `driver` to `mysql` and supply the connection settings. The database must already exist. Native prepares, `utf8mb4`, exception mode, and nonpersistent connections are used; multi-statements are disabled. Use a dedicated application account with only the permissions it needs. For remote connections, set `ssl_ca` to a trusted CA file and require encrypted connections in your MySQL account/server policy. Never derive connection settings from request input or commit real passwords.

The example FPM image includes both drivers. Compose gives PHP a separate writable `database` volume at `/app/var/database`; application source remains read-only. Host CLI runs and container runs use separate SQLite storage. Keep volume backups; `docker compose down -v` deletes named volumes and their data.

Connections are lazy. Endpoints that do not use database classes neither load this subsystem nor open a connection. On first database use, `Database::connection()` reads the `database` section of the same `config.php` and shares one `Connection` during the ordinary PHP-FPM request. The PDO connection opens on the first executed query. Project bootstrap reads that same config file independently; there is no second runtime configuration file or configuration cache. Long-running custom workers would need an explicit connection lifecycle; they are outside RouteJet's current FPM runtime.

## Create a model

Create a class under `app/Models/`. The included example is `app/Models/User.php`:

```php
<?php
declare(strict_types=1);

namespace App\Models;

use RouteJet\Database\Model;

final class User extends Model
{
    protected string $table = 'users';
    protected array $fillable = ['name', 'email'];
}
```

Table names are explicit. Models use `id` by default; override `$primaryKey` to use another integer key column. The initial model helpers support nonnegative integer keys within PHP_INT_MAX, including numeric strings from route parameters. Invalid or overflowing IDs throw `InvalidArgumentException`. This avoids MySQL coercing an ID such as `1foo` into `1`. Text/UUID keys are not supported by these model helpers yet; use a validated table query with a text column when needed.

Models allow no writes until `$fillable` is declared. Unknown fields are rejected rather than silently discarded. This restriction applies to both model helper methods and writes through `$model->query()`. Do not add privileged fields such as `role` or `is_admin` merely to accept an entire request body. Validate incoming fields explicitly before calling the model.

The default `$hidden` list is `['password', 'password_hash', 'remember_token']`. Those columns are removed case-insensitively from model read results, including explicit selects. Override `$hidden` to add your own secret fields, preserving any defaults you still need. Hidden fields are output filtering, not encryption or authorization. The lower-level `Connection::table()` API has no model-specific field restrictions or hidden fields and is for trusted application code.

## Create the schema

Tables are not created during HTTP requests. Run `php bin/routejet migrate` to apply the included User migration using the configured driver. Use [portable migration files](migrations.md) for later schema changes, or developer-owned schema SQL through administration/deployment tooling. Equivalent basic schema examples for the User model:

SQLite:

```sql
CREATE TABLE users (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    name TEXT NOT NULL,
    email TEXT NOT NULL UNIQUE
);
```

MySQL:

```sql
CREATE TABLE users (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(255) NOT NULL,
    email VARCHAR(255) NOT NULL UNIQUE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
```

Use a transactional engine such as InnoDB for MySQL data transactions. Portable migrations create MySQL tables with InnoDB. Database/account creation remains deployment work; the migration runner manages tables inside the selected database.

## Read and write

```php
use App\Models\User;

$users = new User();

$id = $users->create(['name' => 'Ada', 'email' => 'ada@example.test']);
$user = $users->find($id); // array, or null if missing
$changed = $users->update($id, ['name' => 'Ada Lovelace']);
$deleted = $users->delete($id);
```

`create()` returns the generated ID as a string and does not run a second query to retrieve a record. Tables using this method must have an automatically generated integer ID. `update()` and `delete()` return affected-row counts; MySQL may report zero for an update whose values were already identical. There are no automatic timestamps, events, casts, password hashing, or relationships. Store password hashes created with PHP's password API, not plaintext passwords.

## Query filters and pagination

```php
$page = $users->query()
    ->select('id', 'name', 'email')
    ->where('name', 'LIKE', 'Ada%')
    ->orderBy('id', 'DESC')
    ->limit(25)
    ->offset(0)
    ->get();

$first = $users->query()->where('email', 'ada@example.test')->first();
$count = $users->query()->where('name', '!=', 'Bob')->count();
$rows = $users->query()->whereIn('id', [1, 2, 3])->get();
```

Two-argument `where('column', $value)` uses equality. The three-argument form is `where('column', 'operator', $value)`. Supported operators are `=`, `!=`, `<>`, `<`, `<=`, `>`, `>=`, `LIKE`, and `NOT LIKE`. Filters combine with AND. Null equality becomes IS NULL; null inequality becomes IS NOT NULL. An empty whereIn list matches no rows. At most 900 bound values are allowed in one query; chunk larger operations.

Query modifiers return clones, so a base query can be reused without inheriting another caller's filters. `count()` counts all filtered rows and ignores projection, ordering, and pagination. Offset requires a limit. Expressions, joins, raw WHERE clauses, aliases, and dotted identifiers are intentionally excluded. Only simple SQL names up to 64 characters are accepted; select permits `*` by itself. Directions and operators are allowlisted.

```php
$users->query()->where('id', $id)->update(['name' => 'Updated']);
$users->query()->where('id', $id)->delete();
```

Updates and deletes require an explicit filter. Writes reject select, ordering, and pagination modifiers rather than ignoring them. A filter can still intentionally match many rows: it is not a row-authorization check.

## Low-memory iteration

`get()` collects all selected rows into an array. Prefer indexed filters, explicit columns, and a limit for API responses. For larger work, iterate a cursor:

```php
foreach ($users->query()->orderBy('id')->cursor() as $row) {
    // Process this row without retaining every row in memory.
}
```

MySQL results are unbuffered. Finish iteration or unset a retained generator before issuing another query on that connection. The generator closes its statement in a finally block. Do not perform additional queries inside the cursor loop on the same connection; use bounded batches or a separate explicit connection instead. `first()` fetches at most one row and closes its cursor.

## Transactions and explicit connections

```php
use RouteJet\Database\Database;

$connection = Database::connection();
$id = $connection->transaction(function ($connection) {
    $users = new User($connection);
    return $users->create(['name' => 'Grace', 'email' => 'grace@example.test']);
});
```

Exceptions roll back the transaction and are rethrown. Nested transactions are rejected. Finish all work within the callback and do not commit manually inside it. Avoid DDL inside transactions because database engines differ in transactional schema behavior.

For isolated tests or a second database, construct `new Connection($databaseSettings)` and pass it to a model. `Database::configure($databaseSettings)` explicitly replaces the shared connection configuration for the current request/test process.

## SQL injection boundaries

The builder inserts values only as typed PDO parameters. Identifiers cannot be parameters, so table/column names are strictly validated and quoted for the selected driver; SQL operators and sort directions are allowlisted. Pagination uses validated integers. MySQL uses native prepares and disables multiple statements.

These protections separate SQL syntax from values. They do not validate business rules or enforce row access. General query filters retain the database's comparison semantics: validate/cast numeric inputs before filtering numeric columns, particularly with MySQL's string-to-number coercion. The model ID helpers perform this validation for you. Map request-supplied sort/column choices through an application allowlist so clients cannot select arbitrary sensitive fields. LIKE wildcard characters remain wildcards; bound parameters do not change that behavior.

`Connection::execute($sql, $values)` and `Connection::pdo()` are low-level escape hatches for developer-owned SQL. Never concatenate request input into those SQL strings. Parameterize values; never accept SQL fragments from clients. Production error responses remain generic through the HTTP kernel; debug mode can expose database details and must stay off in production.

## Verify

```sh
php tests/database.php
php tests/database.php mysql
```

The SQLite suite uses memory and an isolated temporary WAL file. The MySQL suite reads the MySQL settings from config.php and creates uniquely named TEMPORARY tables, which disappear when its connection closes. It requires a configured test database and CREATE TEMPORARY TABLES permission. To keep test credentials out of project files, pass a separate local test-only configuration path:

```sh
php tests/database.php mysql /absolute/path/test-config.php
```

That test file returns `['database' => ['driver' => 'mysql', 'mysql' => /* connection settings */]]`. Do not commit it or print its contents. Tests cover CRUD, injection payloads, identifier/operator rejection, mass assignment, hidden columns, transactions, cursors, and driver-specific behavior.

```sh
php benchmarks/database.php 10000
```

This compares in-process SQLite lookup overhead against direct prepared PDO calls. It is not an HTTP/FPM throughput or production database benchmark. Real endpoint speed also depends on indexes, query plans, data volume, contention, and network latency.

References: [PDO prepared statements and parameter boundaries](https://www.php.net/manual/en/pdo.prepare.php), [PDO MySQL DSNs](https://www.php.net/manual/en/ref.pdo-mysql.connection.php), [PDO SQLite](https://www.php.net/manual/en/ref.pdo-sqlite.php), [MySQL type conversion](https://dev.mysql.com/doc/refman/8.4/en/type-conversion.html).
