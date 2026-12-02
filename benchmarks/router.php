<?php
declare(strict_types=1);

require dirname(__DIR__) . '/autoload.php';

use RouteJet\Routing\Router;

$iterations = (int) ($argv[1] ?? 100000);
if ($iterations < 1) {
    fwrite(STDERR, "Iterations must be positive.\n");
    exit(1);
}
echo "Router microbenchmark; NOT HTTP/FPM throughput. PHP " . PHP_VERSION . "\n";
foreach ([10, 100, 1000, 10000] as $size) {
    $router = new Router();
    for ($i = 0; $i < $size; ++$i) {
        $router->get('/resources/' . $i, [App\Http\HealthController::class, 'show']);
        $router->get('/api/resource' . $i . '/{id}', [App\Http\HealthController::class, 'user']);
    }
    $router = Router::fromCompiled($router->export());
    foreach (['static' => '/resources/' . ($size - 1), 'parameter' => '/api/resource' . ($size - 1) . '/42'] as $type => $path) {
        for ($i = 0; $i < 1000; ++$i) {
            $router->match('GET', $path);
        }
        $start = hrtime(true);
        for ($i = 0; $i < $iterations; ++$i) {
            $router->match('GET', $path);
        }
        $ns = (hrtime(true) - $start) / $iterations;
        printf("%5d routes/type %-9s %8.1f ns/match; PHP peak allocated %.2f MiB\n", $size, $type, $ns, memory_get_peak_usage(true) / 1048576);
    }
}
