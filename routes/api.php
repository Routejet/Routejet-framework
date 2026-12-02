<?php
declare(strict_types=1);

use App\Http\HealthController;
use RouteJet\Routing\Router;

return static function (Router $router): void {
    $router->get('/health', [HealthController::class, 'show']);
    $router->get('/users/{id}', [HealthController::class, 'user']);
    $router->post('/echo', [HealthController::class, 'echoJson']);
};
