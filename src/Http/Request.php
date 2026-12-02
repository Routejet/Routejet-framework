<?php
declare(strict_types=1);

namespace RouteJet\Http;

final class Request
{
    private ?string $body;
    private bool $jsonParsed = false;
    private mixed $decodedJson = null;

    public function __construct(
        public readonly string $method,
        public readonly string $path,
        private readonly array $query = [],
        private readonly array $server = [],
        ?string $body = null,
    ) {
        $this->body = $body;
    }

    public static function capture(): self
    {
        $path = explode('?', $_SERVER['REQUEST_URI'] ?? '/', 2)[0];
        if ($path === '' || $path[0] !== '/' || preg_match('/[\x00-\x20\x7f]|%(?![0-9a-fA-F]{2})/', $path)) {
            throw new HttpException(400, 'Invalid request path.');
        }
        return new self(strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET'), $path, $_GET, $_SERVER);
    }

    public function query(string $key, mixed $default = null): mixed
    {
        return $this->query[$key] ?? $default;
    }

    public function header(string $name, ?string $default = null): ?string
    {
        $key = strtoupper(str_replace('-', '_', $name));
        return $this->server[in_array($key, ['CONTENT_TYPE', 'CONTENT_LENGTH'], true) ? $key : 'HTTP_' . $key] ?? $default;
    }

    public function body(): string
    {
        if ($this->body === null) {
            $body = file_get_contents('php://input');
            if ($body === false) {
                throw new \RuntimeException('Unable to read request body.');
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
