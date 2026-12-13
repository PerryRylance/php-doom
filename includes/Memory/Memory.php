<?php

namespace PerryRylance\PhpDoom\Memory;

use InvalidArgumentException;

/**
 * The emulated memory: one flat, byte-addressed, little-endian address space, held as a packed PHP array of
 * signed 32-bit words (see "Memory representation" in docs/CONVENTIONS.md for why).
 *
 * The array is also the global `$M`, which is how generated code reaches it (`global $M;`, then `$M[$address >> 2]`;
 * see Access). Constructing a Memory rebinds that global, so one is live at a time.
 *
 * These methods are the checked, reference implementation: they refuse anything real hardware would have
 * faulted on, and they are what the translated libc functions and the tests use. The code the translator emits
 * is not checked, for speed, and is tested against these (and against a plain byte model).
 */
final class Memory
{
    public const GUARD = Layout::GUARD;

    /** @var array<int, int> signed 32-bit words, always in range */
    private array $words;

    /**
     * @param int $size bytes, a multiple of 4
     * @param int $guard bytes at the start that can't be touched
     */
    public function __construct(public readonly int $size, public readonly int $guard = self::GUARD)
    {
        if ($size <= 0 || $size % 4 !== 0)
            throw new InvalidArgumentException("The size must be a positive multiple of 4, not $size");

        if ($guard < 0 || $guard >= $size)
            throw new InvalidArgumentException("The guard of $guard bytes must fit inside $size");

        $this->words = array_fill(0, intdiv($size, 4), 0);

        $GLOBALS['M'] = &$this->words;
    }

    /**
     * @return array<int, int> a copy of the words, for tests
     */
    public function cells(): array
    {
        return $this->words;
    }

    private function check(int $address, int $length): void
    {
        if ($address >= 0 && $address < $this->guard)
            throw new MemoryException(sprintf('Null pointer dereference: 0x%X is in the first %d bytes', $address, $this->guard));

        if ($address < 0 || $length < 0 || $address + $length > $this->size)
            throw new MemoryException(sprintf('0x%X..+%d is outside the %d bytes of memory', $address, $length, $this->size));
    }

    public function read8u(int $address): int
    {
        $this->check($address, 1);

        return ($this->words[$address >> 2] >> (($address & 3) << 3)) & 255;
    }

    public function read8s(int $address): int
    {
        return ($this->read8u($address) ^ 0x80) - 0x80;
    }

    public function read16u(int $address): int
    {
        $this->check($address, 2);

        return $this->byte($address) | ($this->byte($address + 1) << 8);
    }

    public function read16s(int $address): int
    {
        return ($this->read16u($address) ^ 0x8000) - 0x8000;
    }

    public function read32s(int $address): int
    {
        $this->check($address, 4);

        if (($address & 3) === 0)
            return $this->words[$address >> 2];

        return (($this->read32u($address) ^ 0x80000000) - 0x80000000);
    }

    public function read32u(int $address): int
    {
        $this->check($address, 4);

        if (($address & 3) === 0)
            return $this->words[$address >> 2] & 0xFFFFFFFF;

        return $this->byte($address) | ($this->byte($address + 1) << 8) | ($this->byte($address + 2) << 16) | ($this->byte($address + 3) << 24);
    }

    public function write8(int $address, int $value): void
    {
        $this->check($address, 1);

        $this->put($address, $value);
    }

    public function write16(int $address, int $value): void
    {
        $this->check($address, 2);

        $this->put($address, $value);
        $this->put($address + 1, $value >> 8);
    }

    public function write32(int $address, int $value): void
    {
        $this->check($address, 4);

        if (($address & 3) === 0)
        {
            $this->words[$address >> 2] = ($value << 32) >> 32;

            return;
        }

        for ($i = 0; $i < 4; $i++)
            $this->put($address + $i, $value >> (8 * $i));
    }

    /**
     * Unchecked byte read and write, for the methods above that have already checked.
     *
     * @return int<0, 255>
     */
    private function byte(int $address): int
    {
        return ($this->words[$address >> 2] >> (($address & 3) << 3)) & 255;
    }

    private function put(int $address, int $value): void
    {
        $index = $address >> 2;
        $shift = ($address & 3) << 3;

        $this->words[$index] = (((($this->words[$index] & ~(255 << $shift)) | (($value & 255) << $shift))) << 32) >> 32;
    }

    public function readBytes(int $address, int $length): string
    {
        $this->check($address, $length);

        $bytes = '';
        $end = $address + $length;

        // Up to a word boundary, then whole words, then what's left
        for (; $address < $end && ($address & 3) !== 0; $address++)
            $bytes .= chr($this->byte($address));

        $whole = ($end - $address) >> 2;

        if ($whole > 0)
        {
            foreach (array_chunk(array_slice($this->words, $address >> 2, $whole), 4096) as $chunk)
                $bytes .= pack('l*', ...$chunk);

            $address += $whole << 2;
        }

        for (; $address < $end; $address++)
            $bytes .= chr($this->byte($address));

        return $bytes;
    }

    public function writeBytes(int $address, string $bytes): void
    {
        $length = strlen($bytes);

        $this->check($address, $length);

        $offset = 0;

        for (; $offset < $length && (($address + $offset) & 3) !== 0; $offset++)
            $this->put($address + $offset, ord($bytes[$offset]));

        $whole = ($length - $offset) >> 2;

        if ($whole > 0)
        {
            $words = unpack('l*', $bytes, $offset);
            $index = ($address + $offset) >> 2;

            if ($words === false)
                throw new MemoryException('Could not unpack the bytes');

            foreach ($words as $k => $word)
            {
                if ($k > $whole)
                    break;

                if (!is_int($word))
                    throw new MemoryException('Could not unpack the bytes');

                $this->words[$index + $k - 1] = $word;
            }

            $offset += $whole << 2;
        }

        for (; $offset < $length; $offset++)
            $this->put($address + $offset, ord($bytes[$offset]));
    }

    /**
     * The bytes up to the first NUL, as C's string functions see them.
     */
    public function readCString(int $address, int $limit = 1 << 20): string
    {
        $string = '';

        for ($i = 0; $i < $limit; $i++)
        {
            $this->check($address + $i, 1);

            $byte = $this->byte($address + $i);

            if ($byte === 0)
                return $string;

            $string .= chr($byte);
        }

        throw new MemoryException(sprintf('No terminating NUL within %d bytes of 0x%X', $limit, $address));
    }

    public function strlen(int $address): int
    {
        return strlen($this->readCString($address));
    }

    public function memcpy(int $destination, int $source, int $length): void
    {
        // NB: C leaves overlap undefined, so doing it right is always acceptable
        $this->memmove($destination, $source, $length);
    }

    public function memmove(int $destination, int $source, int $length): void
    {
        $this->check($destination, $length);
        $this->check($source, $length);

        if ($length === 0 || $destination === $source)
            return;

        if ((($destination | $source | $length) & 3) === 0)
        {
            $d = $destination >> 2;
            $s = $source >> 2;
            $n = $length >> 2;

            if ($destination < $source)
                for ($i = 0; $i < $n; $i++)
                    $this->words[$d + $i] = $this->words[$s + $i];
            else
                for ($i = $n - 1; $i >= 0; $i--)
                    $this->words[$d + $i] = $this->words[$s + $i];

            return;
        }

        if ($destination < $source)
            for ($i = 0; $i < $length; $i++)
                $this->put($destination + $i, $this->byte($source + $i));
        else
            for ($i = $length - 1; $i >= 0; $i--)
                $this->put($destination + $i, $this->byte($source + $i));
    }

    public function memset(int $destination, int $byte, int $length): void
    {
        $this->check($destination, $length);

        $byte &= 255;
        $i = 0;

        for (; $i < $length && (($destination + $i) & 3) !== 0; $i++)
            $this->put($destination + $i, $byte);

        $word = (($byte * 0x01010101) << 32) >> 32;

        for (; $i + 4 <= $length; $i += 4)
            $this->words[($destination + $i) >> 2] = $word;

        for (; $i < $length; $i++)
            $this->put($destination + $i, $byte);
    }

    /**
     * @return int negative, zero or positive, as the first differing bytes compare as unsigned
     */
    public function memcmp(int $a, int $b, int $length): int
    {
        $this->check($a, $length);
        $this->check($b, $length);

        for ($i = 0; $i < $length; $i++)
        {
            $difference = $this->byte($a + $i) - $this->byte($b + $i);

            if ($difference !== 0)
                return $difference;
        }

        return 0;
    }
}
