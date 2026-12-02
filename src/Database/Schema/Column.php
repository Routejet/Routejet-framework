<?php
declare(strict_types=1);

namespace RouteJet\Database\Schema;

final class Column
{
    public bool $isNullable = false;
    public bool $hasDefault = false;
    public mixed $defaultValue = null;
    public bool $isUnique = false;
    public bool $isIndexed = false;

    public function __construct(public readonly string $name, public readonly string $type, public readonly int $length = 255) {}

    public function nullable(bool $nullable = true): self { $this->isNullable = $nullable; return $this; }
    public function unique(): self { $this->isUnique = true; return $this; }
    public function index(): self { $this->isIndexed = true; return $this; }

    public function default(mixed $value): self
    {
        if (!(is_scalar($value) || $value === null) || (is_float($value) && !is_finite($value))
            || (is_string($value) && str_contains($value, "\0"))) {
            throw new \InvalidArgumentException('Column defaults must be finite scalars or null, without NUL bytes.');
        }
        $this->hasDefault = true;
        $this->defaultValue = $value;
        return $this;
    }
}
