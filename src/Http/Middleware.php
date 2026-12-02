<?php
declare(strict_types=1);

namespace RouteJet\Http;

interface Middleware
{
    /** Call $next($request) to continue, or return a response to stop here. */
    public function handle(Request $request, \Closure $next): Response;
}
