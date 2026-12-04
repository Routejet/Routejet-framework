<?php
declare(strict_types=1);

namespace RouteJet\Http;

final class Request
{
    public readonly string $path;
    private ?string $body;
    private bool $jsonParsed = false;
    private mixed $decodedJson = null;
    private array $attributes = [];

    public function __construct(
        public readonly string $method,
        string $path,
        private readonly array $query = [],
        private readonly array $server = [],
        ?string $body = null,
        private readonly int $maxBodyBytes = 1048576,
    ) {
        if ($maxBodyBytes < 1 || $maxBodyBytes === PHP_INT_MAX) {
            throw new \InvalidArgumentException('Body limit must be a positive integer below PHP_INT_MAX.');
        }
        if (strlen($method) > 32 || !preg_match('/^[!#$%&\'*+.^_`|~0-9A-Z-]+$/D', $method)) {
            throw new HttpException(400, 'Invalid request method.');
        }
        $this->path = self::normalizePath($path);
        $length = $this->header('Content-Length');
        if ($length !== null) {
            if (!preg_match('/^[0-9]+$/D', $length)) {
                throw new HttpException(400, 'Invalid Content-Length.');
            }
            if ((int) $length > $maxBodyBytes) {
                throw new HttpException(413, 'Content Too Large');
            }
        }
        if ($body !== null && strlen($body) > $maxBodyBytes) {
            throw new HttpException(413, 'Content Too Large');
        }
        $this->body = $body;
    }

    public static function capture(int $maxBodyBytes = 1048576): self
    {
        $path = explode('?', $_SERVER['REQUEST_URI'] ?? '/', 2)[0];
        return new self(strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET'), $path, $_GET, $_SERVER, maxBodyBytes: $maxBodyBytes);
    }

    private static function normalizePath(string $path): string
    {
        if (strlen($path) > 8192) {
            throw new HttpException(414, 'URI Too Long');
        }
        if ($path === '' || $path[0] !== '/' || preg_match('/[\x00-\x20\x7f?#]|%(?![0-9a-fA-F]{2})|%2f|%5c/i', $path)) {
            throw new HttpException(400, 'Invalid request path.');
        }
        // Decode before routing so encoded aliases cannot evade static-route middleware.
        // Never decode parameters again: %252f is a literal %2f, not a separator.
        $path = rawurldecode($path);
        if (str_contains($path, '\\') || str_contains($path, '//')
            || preg_match('/[\x00-\x1f\x7f?#]|(?:^|\/)\.{1,2}(?:\/|$)/', $path)
            || preg_match('//u', $path) !== 1) {
            throw new HttpException(400, 'Invalid request path.');
        }
        return $path;
    }

    public function query(string $key, mixed $default = null): mixed
    {
        return $this->query[$key] ?? $default;
    }

    public function withAttribute(string $name, mixed $value): self
    {
        $clone = clone $this;
        $clone->attributes[$name] = $value;
        return $clone;
    }

    public function attribute(string $name, mixed $default = null): mixed
    {
        return array_key_exists($name, $this->attributes) ? $this->attributes[$name] : $default;
    }

    public function ip(): string
    {
        $ip = $this->server['REMOTE_ADDR'] ?? '';
        return is_string($ip) ? $ip : '';
    }

    public function header(string $name, ?string $default = null): ?string
    {
        $key = strtoupper(str_replace('-', '_', $name));
        return $this->server[in_array($key, ['CONTENT_TYPE', 'CONTENT_LENGTH'], true) ? $key : 'HTTP_' . $key] ?? $default;
    }

    public function body(): string
    {
        if ($this->body === null) {
            // Bound the read itself, including bodies with no Content-Length.
            $body = file_get_contents('php://input', false, null, 0, $this->maxBodyBytes + 1);
            if ($body === false) {
                throw new \RuntimeException('Unable to read request body.');
            }
            if (strlen($body) > $this->maxBodyBytes) {
                throw new HttpException(413, 'Content Too Large');
            }
            $this->body = $body;
        }
        return $this->body;
    }

    public function json(): mixed
    {
        if (!$this->jsonParsed) {
            try {
                $this->decodedJson = json_decode($this->body(), true, 512, JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                throw new HttpException(400, 'Invalid JSON body.');
            }
            $this->jsonParsed = true;
        }
        return $this->decodedJson;
    }
}
