<?php
declare(strict_types=1);

namespace RouteJet;

use RouteJet\Http\Kernel;
use RouteJet\Http\Request;
use RouteJet\Http\Response;
use RouteJet\Routing\Router;

final class Application
{
    /** @param list<class-string<\RouteJet\Http\Middleware>> $middleware */
    public function __construct(
        private readonly string $basePath,
        private readonly bool $debug = false,
        private readonly array $middleware = [],
        private readonly int $maxBodyBytes = 1048576,
    ) {}

    public function kernel(): Kernel
    {
        $cache = $this->basePath . '/var/cache/routes.php';
        if (is_file($cache)) {
            $router = Router::fromCompiled(require $cache);
        } else {
            $router = new Router();
            $register = require $this->basePath . '/routes/api.php';
            $register($router);
        }
        return new Kernel($router, $this->debug, $this->middleware);
    }

    public function run(): void
    {
        try {
            $kernel = $this->kernel();
            $response = $kernel->handle(Request::capture($this->maxBodyBytes));
        } catch (\Throwable $exception) {
            // Bootstrap failures must also produce a safe API response.
            if (isset($kernel)) {
                $response = $kernel->error($exception);
            } else {
                error_log((string) $exception);
                $response = Response::json(['error' => 'Internal Server Error'], 500, ['Cache-Control' => 'no-store']);
            }
        }
        $response->emit(($_SERVER['REQUEST_METHOD'] ?? '') === 'HEAD');
    }
}
