<?php

namespace PerryRylance\PhpDoom\Elf;

final readonly class Symbol
{
    public const OBJECT = 1;
    public const FUNC = 2;
    public const SECTION = 3;

    public function __construct(
        public int $index,
        public string $name,
        public int $value,
        public int $size,
        public int $type,
        public bool $isGlobal,
        public int $section
    ) {
        $this->isUndefined = $section === 0;
    }

    public bool $isUndefined;
}
