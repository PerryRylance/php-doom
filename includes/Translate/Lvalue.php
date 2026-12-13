<?php

namespace PerryRylance\PhpDoom\Translate;

/**
 * A place that can be read and assigned: its PHP code is both.
 */
final readonly class Lvalue
{
    public function __construct(public string $code, public CType $type, public bool $pure = true) {}

    public function read(): Expr
    {
        return new Expr($this->code, $this->type);
    }
}
