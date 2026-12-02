<?php
declare(strict_types=1);

namespace RouteJet\Http;

use RouteJet\Routing\Dispatcher;
use RouteJet\Routing\Router;

final class Kernel
{
    /** @param list<class-string<Middleware>> $middleware Global middleware, outermost first. */
    public function __construct(
        private readonly Router $router,
        private readonly bool $debug = false,
        private readonly array $middleware = [],
    ) {
        if ($middleware !== []) {
            Pipeline::validate($middleware);
        }
    }

    public function handle(Request $request): Response
    {
        try {
            return $this->middleware === []
                ? $this->dispatch($request)
                : Pipeline::run($request, $this->middleware, fn (Request $r): Response => $this->dispatch($r));
        } catch (\Throwable $exception) {
            return $this->error($exception);
        }
    }

    private function dispatch(Request $request): Response
    {
        try {
            [$handler, $parameters, $middleware] = $this->router->match($request->method, $request->path);
            return $middleware === []
                ? $this->invoke($handler, $request, $parameters)
                : Pipeline::run($request, $middleware, fn (Request $r): Response => $this->invoke($handler, $r, $parameters));
        } catch (\Throwable $exception) {
            return $this->error($exception);
        }
    }

    private function invoke(mixed $handler, Request $request, array $parameters): Response
    {
        $result = (new Dispatcher())->dispatch($handler, $request, $parameters);
        return $result instanceof Response ? $result : Response::json($result);
    }

    public function error(\Throwable $exception): Response
    {
        if ($exception instanceof HttpException) {
            return $exception->status === 204
                ? new Response('', 204, $exception->headers)
                : Response::json(['error' => $exception->getMessage()], $exception->status, $exception->headers);
        }
        error_log((string) $exception);
        return Response::json(['error' => $this->debug ? $exception->getMessage() : 'Internal Server Error'], 500);
    }
}
