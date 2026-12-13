<?php

namespace PerryRylance\PhpDoom\Translate;

/**
 * A place that can be read and assigned. It is one of two kinds:
 *
 *  - plain: a PHP variable, a global in `$GLOBALS`, or an element of a plain array. `code` is both its value and an assignable
 *    place, e.g. `$x`, `$GLOBALS[G::X]`, `$GLOBALS[G::TABLE][$i]`, `$GLOBALS[G::PLAYER]['health']`
 *  - in memory: it has an address, and is read and written with the memory access forms
 */
final readonly class Lvalue
{
    private function __construct(
        public ?string $code,
        public CType $type,
        public bool $pure,
        public ?Expr $address
    ) {}

    public static function plain(string $code, CType $type, bool $pure = true): self
    {
        return new self($code, $type, $pure, null);
    }

    public static function memory(Expr $address, CType $type, bool $pure = true): self
    {
        return new self(null, $type, $pure, $address);
    }

    public function inMemory(): bool
    {
        return $this->address !== null;
    }

    /**
     * The code of a plain place.
     */
    public function place(): string
    {
        return $this->code ?? throw new \LogicException('A place in memory has no PHP code');
    }
}
