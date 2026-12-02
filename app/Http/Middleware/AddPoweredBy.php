<?php
declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use RouteJet\Http\Middleware;
use RouteJet\Http\Request;
use RouteJet\Http\Response;

/** An optional example; register only on endpoints that need this header. */
final class AddPoweredBy implements Middleware
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        return new Response($response->body, $response->status,
            ['X-Powered-By' => 'RouteJet'] + $response->headers);
    }
}
