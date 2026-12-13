<?php

namespace PerryRylance\PhpDoom\Index;

use InvalidArgumentException;

/**
 * One C variable, and where it lives (see "Where variables live" in docs/CONVENTIONS.md).
 */
final readonly class Variable
{
    /**
     * @param list<string> $reasons why it escapes (empty if it doesn't), at most a few of them
     */
    public function __construct(
        public string $key,
        public string $name,
        public Scope $scope,
        public ?string $function,
        public string $type,
        public Shape $shape,
        public bool $escapes,
        public array $reasons
    ) {}

    public function tier(): int
    {
        if ($this->escapes)
            return 3;

        return $this->shape === Shape::Scalar ? 1 : 2;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'key' => $this->key,
            'name' => $this->name,
            'scope' => $this->scope->value,
            'function' => $this->function,
            'type' => $this->type,
            'shape' => $this->shape->value,
            'tier' => $this->tier(),
            'reasons' => $this->reasons
        ];
    }

    /**
     * @param array<mixed> $data as toArray() makes it
     */
    public static function fromArray(array $data): self
    {
        $key = $data['key'] ?? null;
        $name = $data['name'] ?? null;
        $scope = is_string($data['scope'] ?? null) ? Scope::tryFrom($data['scope']) : null;
        $function = $data['function'] ?? null;
        $type = $data['type'] ?? null;
        $shape = is_string($data['shape'] ?? null) ? Shape::tryFrom($data['shape']) : null;
        $tier = $data['tier'] ?? null;
        $reasons = $data['reasons'] ?? null;

        if (!is_string($key) || !is_string($name) || $scope === null || !(is_string($function) || $function === null)
            || !is_string($type) || $shape === null || !is_int($tier) || !is_array($reasons))
            throw new InvalidArgumentException('Not a variable');

        $strings = [];

        foreach ($reasons as $reason)
            if (is_string($reason))
                $strings []= $reason;

        $variable = new self($key, $name, $scope, $function, $type, $shape, $tier === 3, $strings);

        if ($variable->tier() !== $tier)
            throw new InvalidArgumentException("$key says tier $tier, but its shape makes it tier " . $variable->tier());

        return $variable;
    }
}
