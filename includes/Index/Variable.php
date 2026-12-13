<?php

namespace PerryRylance\PhpDoom\Index;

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
}
