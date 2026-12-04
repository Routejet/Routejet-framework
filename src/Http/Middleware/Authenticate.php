<?php
declare(strict_types=1);

namespace RouteJet\Http\Middleware;

use RouteJet\Auth\Auth;
use RouteJet\Http\Middleware;
use RouteJet\Http\Request;
use RouteJet\Http\Response;

/** Route middleware: requires a valid Bearer access token when auth is enabled. */
final class Authenticate implements Middleware
{
    public function handle(Request $request, \Closure $next): Response
    {
        if (Auth::enabled()) {
            return $next(Auth::authenticate($request));
        }
        if (Auth::debug()) {
            return $next($request);
        }
        error_log('RouteJet auth is disabled; protected route refused.');
        return Response::json(['error' => 'Authentication is disabled'], 503, ['Cache-Control' => 'no-store']);
    }
}
