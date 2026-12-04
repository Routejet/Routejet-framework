<?php
declare(strict_types=1);

use App\Http\AuthController;
use App\Http\HealthController;
use RouteJet\Routing\Router;

return static function (Router $router): void {
    $router->get('/health', [HealthController::class, 'show']);
    $router->get('/users/{id}', [HealthController::class, 'user']);
    $router->post('/echo', [HealthController::class, 'echoJson']);

    // Authentication. Each action answers 404 while auth is disabled in config.php.
    $router->post('/auth/register', [AuthController::class, 'register']);
    $router->post('/auth/login', [AuthController::class, 'login']);
    $router->post('/auth/refresh', [AuthController::class, 'refresh']);
    $router->post('/auth/logout', [AuthController::class, 'logout']);
    $router->post('/auth/logout-all', [AuthController::class, 'logoutAll']);
    $router->get('/auth/me', [AuthController::class, 'me']);
};
