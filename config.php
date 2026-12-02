<?php
declare(strict_types=1);

return [
    // Keep disabled in production. Enables exception messages in API responses.
    'debug' => false,

    // Maximum request body size in bytes (1 MiB). Match the Nginx limit too.
    'max_body_bytes' => 1048576,

    // Global middleware class names, in execution order.
    'middleware' => [],
];
