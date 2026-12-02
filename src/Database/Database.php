<?php
declare(strict_types=1);

namespace RouteJet\Database;

final class Database
{
    private static ?Connection $connection = null;

    /** One lazy, nonpersistent connection per ordinary PHP-FPM request. */
    public static function connection(): Connection
    {
        if (self::$connection === null) {
            $config = require dirname(__DIR__, 2) . '/config.php';
            self::$connection = new Connection($config['database']);
        }
        return self::$connection;
    }

    /** Explicit override for tests or separately bootstrapped applications. */
    public static function configure(#[\SensitiveParameter] array $config): void
    {
        self::$connection = new Connection($config);
    }
}
