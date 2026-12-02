<?php
declare(strict_types=1);

namespace RouteJet\Http;

final class Response
{
    public function __construct(
        public readonly string $body = '',
        public readonly int $status = 200,
        public readonly array $headers = [],
    ) {
        if ($status < 200 || $status > 599) {
            throw new \InvalidArgumentException('Response status must be between 200 and 599.');
        }
        $seen = [];
        foreach ($headers as $name => $value) {
            if (!is_string($name) || !preg_match('/^[!#$%&\'*+.^_`|~0-9a-z-]+$/iD', $name)
                || !is_string($value) || preg_match('/[\x00-\x08\x0a-\x1f\x7f]/', $value)) {
                throw new \InvalidArgumentException('Invalid response header.');
            }
            $key = strtolower($name);
            if (isset($seen[$key])) {
                throw new \InvalidArgumentException('Duplicate response header: ' . $name);
            }
            if (in_array($key, ['content-length', 'transfer-encoding'], true)) {
                throw new \InvalidArgumentException('Response framing is managed by the HTTP server.');
            }
            $seen[$key] = true;
        }
    }

    public static function json(mixed $data, int $status = 200, array $headers = []): self
    {
        foreach ($headers as $name => $value) {
            if (is_string($name) && strcasecmp($name, 'Content-Type') === 0) {
                throw new \InvalidArgumentException('JSON responses set their own Content-Type.');
            }
        }
        return new self(json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), $status,
            ['Content-Type' => 'application/json; charset=utf-8'] + $headers);
    }

    public function emit(bool $head = false): void
    {
        http_response_code($this->status);
        // Raw responses are text unless a handler explicitly selects another type.
        header('Content-Type: text/plain; charset=utf-8', true);
        foreach ($this->headers as $name => $value) {
            header($name . ': ' . $value, true);
        }
        header('X-Content-Type-Options: nosniff', true);
        if (!$head && $this->status !== 204 && $this->status !== 304 && $this->status !== 205) {
            echo $this->body;
        }
    }
}
