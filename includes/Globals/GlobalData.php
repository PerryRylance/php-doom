<?php

namespace PerryRylance\PhpDoom\Globals;

use PerryRylance\PhpDoom\Elf\ElfObject;
use PerryRylance\PhpDoom\Elf\Relocation;
use PerryRylance\PhpDoom\Elf\Symbol;
use PerryRylance\PhpDoom\Index\Variable;

/**
 * A C global, and what the compiler made of it: where it is in which object, its initial bytes, and which of those
 * bytes are addresses of other things.
 */
final readonly class GlobalData
{
    public function __construct(
        public Variable $variable,
        public string $source,
        public ElfObject $object,
        public Symbol $symbol
    ) {}

    public function size(): int
    {
        return $this->symbol->size;
    }

    public function bytes(): string
    {
        return $this->object->bytesOfSymbol($this->symbol);
    }

    public function isZero(): bool
    {
        return $this->object->isZero($this->symbol);
    }

    /**
     * @return list<Relocation>
     */
    public function relocations(): array
    {
        return $this->object->relocationsOfSymbol($this->symbol);
    }
}
