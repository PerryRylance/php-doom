<?php

namespace PerryRylance\PhpDoom\Memory;

use InvalidArgumentException;

/**
 * malloc, for the few places Doom calls it directly (startup, and the platform code). Doom's own memory is managed
 * by its zone allocator, which is translated like the rest of the code and runs on top of one big allocation
 * from here.
 *
 * It never reuses memory, so free() does nothing, and everything it returns is still zero from when the memory
 * was made (so calloc needs nothing extra).
 */
final class BumpAllocator
{
    private int $next;

    public function __construct(private int $start, private int $end)
    {
        if ($start < Layout::GUARD || $end < $start)
            throw new InvalidArgumentException("The heap $start..$end isn't a region after the guard page");

        $this->next = $start;
    }

    /**
     * @return int the address, or 0 if there isn't room (as malloc does)
     */
    public function allocate(int $bytes, int $align = 8): int
    {
        if ($bytes < 0 || $bytes > $this->end - $this->start)
            return 0;

        $address = ($this->next + $align - 1) & ~($align - 1);

        // NB: Even zero bytes advances, so that every allocation is a different address
        $size = max($bytes, 1);

        if ($address + $size > $this->end)
            return 0;

        $this->next = $address + $size;

        return $address;
    }

    public function free(int $address): void
    {
        // NB: Deliberately nothing
    }

    public function used(): int
    {
        return $this->next - $this->start;
    }

    public function remaining(): int
    {
        return $this->end - $this->next;
    }
}
