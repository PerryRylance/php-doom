<?php

namespace PerryRylance\PhpDoom\Memory;

use InvalidArgumentException;

/**
 * Builds the data segment at translation time: the addresses of globals and string literals that live in memory,
 * and the bytes they start with. Addresses are final, so the translator can write them into the code it emits, and
 * the image is loaded at Layout::GUARD when the program starts.
 */
final class DataSegment
{
    private int $next = Layout::GUARD;

    /** @var array<int, string> address => bytes that were set */
    private array $initial = [];

    /** @var array<int, int> address => size, for checking what was set was reserved */
    private array $reserved = [];

    /** @var array<string, int> literal => address */
    private array $strings = [];

    public function reserve(int $size, int $align = 4): int
    {
        if ($size < 0 || $align < 1 || ($align & ($align - 1)) !== 0)
            throw new InvalidArgumentException("Can't reserve $size bytes aligned to $align");

        $address = ($this->next + $align - 1) & ~($align - 1);

        $this->next = $address + $size;
        $this->reserved[$address] = $size;

        return $address;
    }

    /**
     * A NUL-terminated string. The same literal always has the same address.
     */
    public function string(string $literal): int
    {
        if (str_contains($literal, "\0"))
            throw new InvalidArgumentException("A string literal can't contain a NUL");

        if (isset($this->strings[$literal]))
            return $this->strings[$literal];

        $address = $this->reserve(strlen($literal) + 1, 1);

        $this->set($address, $literal . "\0");

        return $this->strings[$literal] = $address;
    }

    /**
     * @return array<string, int> every literal interned so far, and its address
     */
    public function strings(): array
    {
        return $this->strings;
    }

    /**
     * Sets the initial bytes of something that was reserved.
     */
    public function set(int $address, string $bytes): void
    {
        foreach ($this->reserved as $start => $size)
            if ($address >= $start && $address + strlen($bytes) <= $start + $size)
            {
                $this->initial[$address] = $bytes;

                return;
            }

        throw new InvalidArgumentException("$address..+" . strlen($bytes) . " isn't inside anything that was reserved");
    }

    /**
     * The first address after what has been used, rounded up to 16.
     */
    public function end(): int
    {
        return Layout::GUARD + $this->size();
    }

    public function size(): int
    {
        return (($this->next - Layout::GUARD) + 15) & ~15;
    }

    /**
     * Only the parts that were given bytes, by address, in address order. The rest is zeros, which is how memory starts.
     *
     * @return array<int, string>
     */
    public function chunks(): array
    {
        $chunks = $this->initial;
        ksort($chunks);

        return $chunks;
    }

    /**
     * The bytes of the segment, to be loaded at Layout::GUARD.
     */
    public function image(): string
    {
        $image = str_repeat("\0", $this->size());

        foreach ($this->initial as $address => $bytes)
            $image = substr_replace($image, $bytes, $address - Layout::GUARD, strlen($bytes));

        return $image;
    }
}
