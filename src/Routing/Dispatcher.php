<?php
declare(strict_types=1);

namespace RouteJet\Routing;

use RouteJet\Http\Request;

final class Dispatcher
{
    public function dispatch(mixed $handler, Request $request, array $parameters): mixed
    {
        if (is_array($handler)) {
            $handler = [new $handler[0](), $handler[1]];
        }
        return $handler($request, ...$parameters);
    }
}
