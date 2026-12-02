<?php
declare(strict_types=1);

require dirname(__DIR__) . '/autoload.php';

return new RouteJet\Application(
    dirname(__DIR__),
    debug: getenv('APP_DEBUG') === '1',
    middleware: [], // Global middleware class names, in execution order.
);
