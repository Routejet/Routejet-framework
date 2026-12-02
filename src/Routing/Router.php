<?php
declare(strict_types=1);

namespace RouteJet\Routing;

use RouteJet\Http\HttpException;

final class Router
{
    private const METHODS = ['GET', 'HEAD', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'];
    private array $static = [];
    private array $dynamic = [];

    public function get(string $path, mixed $handler): self { return $this->add('GET', $path, $handler); }
    public function head(string $path, mixed $handler): self { return $this->add('HEAD', $path, $handler); }
    public function post(string $path, mixed $handler): self { return $this->add('POST', $path, $handler); }
    public function put(string $path, mixed $handler): self { return $this->add('PUT', $path, $handler); }
    public function patch(string $path, mixed $handler): self { return $this->add('PATCH', $path, $handler); }
    public function delete(string $path, mixed $handler): self { return $this->add('DELETE', $path, $handler); }
    public function options(string $path, mixed $handler): self { return $this->add('OPTIONS', $path, $handler); }

    public function add(string $method, string $path, mixed $handler): self
    {
        if (!in_array($method, self::METHODS, true)) {
            throw new \InvalidArgumentException('Unsupported route method: ' . $method);
        }
        if (!($handler instanceof \Closure) && !(is_array($handler) && count($handler) === 2
            && isset($handler[0], $handler[1]) && is_string($handler[0]) && is_string($handler[1])
            && $handler[0] !== '' && $handler[1] !== '')) {
            throw new \InvalidArgumentException('Use a closure or [Controller::class, method].');
        }
        if ($path === '' || $path[0] !== '/' || preg_match('/[\s?#%\x00-\x1f\x7f]/', $path)) {
            throw new \InvalidArgumentException('Routes must use an absolute, unescaped path without query strings.');
        }

        if (!str_contains($path, '{') && !str_contains($path, '}')) {
            if (isset($this->static[$method][$path])) {
                throw new \InvalidArgumentException('Duplicate route: ' . $method . ' ' . $path);
            }
            $this->static[$method][$path] = $handler;
            return $this;
        }

        $names = [];
        $parts = explode('/', $path);
        foreach ($parts as &$part) {
            if (preg_match('/^\{([a-zA-Z_][a-zA-Z0-9_]*)\}$/D', $part, $match)) {
                if (in_array($match[1], $names, true)) {
                    throw new \InvalidArgumentException('Duplicate parameter: ' . $match[1]);
                }
                $names[] = $match[1];
                $part = '([^/]+)';
            } else {
                if (str_contains($part, '{') || str_contains($part, '}')) {
                    throw new \InvalidArgumentException('Parameters must occupy a complete path segment.');
                }
                $part = preg_quote($part, '~');
            }
        }
        unset($part);
        $pattern = '~^' . implode('/', $parts) . '$~D';
        $bucket = substr($path, 0, strpos($path, '{'));
        $count = substr_count($path, '/');
        foreach ($this->dynamic[$method][$bucket][$count] ?? [] as $route) {
            if ($route[0] === $pattern) {
                throw new \InvalidArgumentException('Ambiguous route: ' . $method . ' ' . $path);
            }
        }
        $this->dynamic[$method][$bucket][$count][] = [$pattern, $handler];
        return $this;
    }

    /** @return array{0: mixed, 1: list<string>} */
    public function match(string $method, string $path): array
    {
        $match = $this->find($method, $path);
        if ($match === null && $method === 'HEAD') {
            $match = $this->find('GET', $path);
        }
        if ($match !== null) {
            return $match;
        }
        $allow = [];
        foreach (self::METHODS as $candidate) {
            if ($this->find($candidate, $path) !== null) {
                $allow[$candidate] = true;
                if ($candidate === 'GET') {
                    $allow['HEAD'] = true;
                }
            }
        }
        if ($allow === []) {
            throw new HttpException(404, 'Not Found');
        }
        $allow['OPTIONS'] = true;
        $headers = ['Allow' => implode(', ', array_keys($allow))];
        throw new HttpException($method === 'OPTIONS' ? 204 : 405, $method === 'OPTIONS' ? '' : 'Method Not Allowed', $headers);
    }

    private function find(string $method, string $path): ?array
    {
        if (isset($this->static[$method][$path])) {
            return [$this->static[$method][$path], []];
        }
        if (!isset($this->dynamic[$method])) {
            return null;
        }
        $count = substr_count($path, '/');
        // Try the longest literal prefix first. This keeps /api/resourceN/{id}
        // routes out of one shared linear scan while retaining wildcard fallbacks.
        $offset = strrpos($path, '/');
        while ($offset !== false) {
            $key = substr($path, 0, $offset + 1);
            foreach ($this->dynamic[$method][$key][$count] ?? [] as [$pattern, $handler]) {
                if (preg_match($pattern, $path, $matches) === 1) {
                    array_shift($matches);
                    return [$handler, array_map('rawurldecode', $matches)];
                }
            }
            $offset = $offset === 0 ? false : strrpos(substr($path, 0, $offset), '/');
        }
        return null;
    }

    public function export(): array
    {
        foreach ($this->static as $routes) {
            foreach ($routes as $handler) {
                self::assertCacheable($handler);
            }
        }
        foreach ($this->dynamic as $buckets) {
            foreach ($buckets as $counts) {
                foreach ($counts as $routes) {
                    foreach ($routes as $route) {
                        self::assertCacheable($route[1]);
                    }
                }
            }
        }
        return ['version' => 1, 'static' => $this->static, 'dynamic' => $this->dynamic];
    }

    public static function fromCompiled(array $table): self
    {
        if (($table['version'] ?? null) !== 1 || !is_array($table['static'] ?? null) || !is_array($table['dynamic'] ?? null)) {
            throw new \RuntimeException('Invalid route cache. Rebuild it with php bin/routejet routes:cache.');
        }
        $router = new self();
        $router->static = $table['static'];
        $router->dynamic = $table['dynamic'];
        return $router;
    }

    private static function assertCacheable(mixed $handler): void
    {
        if ($handler instanceof \Closure) {
            throw new \LogicException('Closure routes cannot be cached. Use controller handlers.');
        }
    }
}
