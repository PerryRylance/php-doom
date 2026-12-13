<?php

namespace PerryRylance\PhpDoom\Memory;

use InvalidArgumentException;

/**
 * Where everything lives in the emulated address space, in bytes:
 *
 *   [0, GUARD)                     nothing: so that NULL, and small offsets from it, are caught
 *   [dataStart, dataEnd)           globals and string literals that need an address (see DataSegment)
 *   [stackStart, stackTop)         the emulated stack, for locals that need an address. It grows down from stackTop
 *   [heapStart, heapEnd)           everything malloc'd, including Doom's zone (see BumpAllocator)
 *
 * Every boundary is a multiple of 16.
 */
final readonly class Layout
{
    /** The first page. Reading or writing it is a null dereference */
    public const GUARD = 4096;

    /** Doom's zone is this big by default, and is one malloc */
    public const ZONE = 6 * 1024 * 1024;

    public int $dataStart;
    public int $dataEnd;
    public int $stackStart;
    public int $stackTop;
    public int $heapStart;
    public int $heapEnd;
    public int $size;

    public function __construct(int $dataSize, int $stackSize, int $heapSize)
    {
        foreach ([$dataSize, $stackSize, $heapSize] as $bytes)
            if ($bytes < 0)
                throw new InvalidArgumentException('A region cannot have a negative size');

        $this->dataStart = self::GUARD;
        $this->dataEnd = $this->dataStart + self::round($dataSize);
        $this->stackStart = $this->dataEnd;
        $this->stackTop = $this->stackStart + self::round($stackSize);
        $this->heapStart = $this->stackTop;
        $this->heapEnd = $this->heapStart + self::round($heapSize);
        $this->size = $this->heapEnd;
    }

    /**
     * The usual layout: a 256 KB stack, and a heap for the zone with 2 MB over for everything else Doom mallocs.
     */
    public static function forData(int $dataSize): self
    {
        return new self($dataSize, 256 * 1024, self::ZONE + 2 * 1024 * 1024);
    }

    private static function round(int $bytes): int
    {
        return ($bytes + 15) & ~15;
    }
}
