<?php
declare(strict_types=1);

namespace RouteJet\Http;

use RouteJet\Routing\Dispatcher;
use RouteJet\Routing\Router;

final class Kernel
{
    public function __construct(private readonly Router $router, private readonly bool $debug = false) {}

    public function handle(Request $request): Response
    {
        try {
            [$handler, $parameters] = $this->router->match($request->method, $request->path);
            $result = (new Dispatcher())->dispatch($handler, $request, $parameters);
            return $result instanceof Response ? $result : Response::json($result);
        } catch (\Throwable $exception) {
            return $this->error($exception);
        }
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
