<?php
declare(strict_types=1);

namespace RouteJet\Http;

/** @internal */
final class Pipeline
{
    /** @param list<class-string<Middleware>> $middleware */
    public static function validate(array $middleware): void
    {
        if (!array_is_list($middleware)) {
            throw new \InvalidArgumentException('Middleware must be a list of class names.');
        }
        foreach ($middleware as $class) {
            if (!is_string($class) || !is_a($class, Middleware::class, true)) {
                throw new \InvalidArgumentException('Middleware classes must implement ' . Middleware::class . '.');
            }
        }
    }

    /** @param list<class-string<Middleware>> $middleware */
    public static function run(Request $request, array $middleware, \Closure $destination): Response
    {
        return self::step($request, $middleware, $destination, 0);
    }

    private static function step(Request $request, array $middleware, \Closure $destination, int $index): Response
    {
        if (!isset($middleware[$index])) {
            return $destination($request);
        }
        // Construct only when reached, so short-circuits skip downstream objects.
        $instance = new $middleware[$index]();
        return $instance->handle($request, static fn (Request $nextRequest): Response =>
            self::step($nextRequest, $middleware, $destination, $index + 1));
    }
}
