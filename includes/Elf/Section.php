<?php

namespace PerryRylance\PhpDoom\Elf;

final readonly class Section
{
    public const PROGBITS = 1;
    public const NOBITS = 8;
    public const WRITE = 0x1;
    public const ALLOC = 0x2;
    public const EXEC = 0x4;

    public function __construct(
        public int $index,
        public string $name,
        public int $type,
        public int $flags,
        public int $offset,
        public int $size,
        public int $link,
        public int $info,
        public int $align
    ) {
        $this->isData = ($flags & self::ALLOC) !== 0 && ($flags & self::EXEC) === 0 && ($type === self::PROGBITS || $type === self::NOBITS);
    }

    public bool $isData;
}
