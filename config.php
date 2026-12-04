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

    // JWT authentication (HS256). Disabled: /auth/* returns 404 and the middleware
    // passes requests through when debug is true, or returns 503 when debug is false.
    'auth' => [
        'enabled' => false,
        // At least 32 random bytes. Generate with: php routejet auth:secret
        'secret' => '',
        'issuer' => 'routejet',
        'access_ttl' => 900,          // seconds (15 minutes)
        'refresh_ttl' => 2592000,     // seconds (30 days)
        'leeway' => 30,               // clock skew allowed when checking exp/iat
        'login_max_attempts' => 5,    // failed logins per email+IP ...
        'login_max_attempts_per_ip' => 20, // failed logins per IP across all emails ...
        'login_window' => 900,        // ... within this many seconds
    ],
];
