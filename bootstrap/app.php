<?php
declare(strict_types=1);

require dirname(__DIR__) . '/autoload.php';

$config = require dirname(__DIR__) . '/config.php';

RouteJet\Auth\Auth::configure($config['auth'] ?? [], $config['debug']);

return new RouteJet\Application(
    dirname(__DIR__),
    debug: $config['debug'],
    middleware: $config['middleware'],
    maxBodyBytes: $config['max_body_bytes'] ?? 1048576,
);
