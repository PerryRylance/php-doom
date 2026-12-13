<?php

namespace PerryRylance\PhpDoom\Elf;

/**
 * A 32-bit absolute address in the data that the linker would fill in: the address of `symbol`, plus `addend`.
 */
final readonly class Relocation
{
    public function __construct(
        public int $offset,
        public Symbol $symbol,
        public int $addend
    ) {}
}
