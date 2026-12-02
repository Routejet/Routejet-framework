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
        foreach ($headers as $name => $value) {
            if (!is_string($name) || !preg_match('/^[!#$%&\'*+.^_`|~0-9a-z-]+$/iD', $name)
                || !is_string($value) || preg_match('/[\r\n\x00]/', $value)) {
                throw new \InvalidArgumentException('Invalid response header.');
            }
        }
    }

    public static function json(mixed $data, int $status = 200, array $headers = []): self
    {
        return new self(json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), $status,
            ['Content-Type' => 'application/json; charset=utf-8'] + $headers);
    }

    public function emit(bool $head = false): void
    {
        http_response_code($this->status);
        foreach ($this->headers as $name => $value) {
            header($name . ': ' . $value, true);
        }
        if (!$head && $this->status !== 204 && $this->status !== 304 && $this->status !== 205) {
            echo $this->body;
        }
    }
}
