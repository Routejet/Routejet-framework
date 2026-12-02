<?php
declare(strict_types=1);

require dirname(__DIR__) . '/autoload.php';

return new RouteJet\Application(dirname(__DIR__), getenv('APP_DEBUG') === '1');
