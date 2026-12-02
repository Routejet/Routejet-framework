<?php
declare(strict_types=1);

return [
    // Keep disabled in production. Enables exception messages in API responses.
    'debug' => false,

    // Maximum request body size in bytes (1 MiB). Match the Nginx limit too.
    'max_body_bytes' => 1048576,

    // Global middleware class names, in execution order.
    'middleware' => [],

    // Connections are opened only when a database query is executed.
    'database' => [
        'driver' => 'sqlite', // sqlite or mysql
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
            'password' => '', // Supply deployment credentials here; never commit them.
            'ssl_ca' => null, // Use a trusted CA file for remote TLS connections.
        ],
    ],
];
