<?php
declare(strict_types=1);

namespace RouteJet\Http;

final class HttpException extends \RuntimeException
{
    public function __construct(public readonly int $status, string $message, public readonly array $headers = [])
    {
        if ($status !== 204 && ($status < 400 || $status > 599)) {
            throw new \InvalidArgumentException('HTTP exception status must be 204 or between 400 and 599.');
        }
        parent::__construct($message);
    }
}
