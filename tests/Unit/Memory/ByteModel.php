<?php

namespace Tests\Unit\Memory;

/**
 * The simplest possible memory: a PHP array of bytes, with multi-byte values assembled one byte at a time,
 * little-endian like i386. Slow and obviously right, so that the real thing is checked against something that
 * shares none of its tricks.
 */
final class ByteModel
{
    /** @var array<int, int> */
    public array $bytes;

    public function __construct(int $size)
    {
        $this->bytes = array_fill(0, $size, 0);
    }

    public static function random(int $size, int $seed): self
    {
        mt_srand($seed);

        $model = new self($size);

        for ($i = 0; $i < $size; $i++)
            $model->bytes[$i] = mt_rand(0, 255);

        return $model;
    }

    public function read(int $address, int $width, bool $signed): int
    {
        $value = 0;

        for ($i = 0; $i < $width; $i++)
            $value |= $this->bytes[$address + $i] << (8 * $i);

        if ($signed && $value >= 1 << (8 * $width - 1))
            $value -= 1 << (8 * $width);

        return $value;
    }

    public function write(int $address, int $width, int $value): void
    {
        for ($i = 0; $i < $width; $i++)
            $this->bytes[$address + $i] = ($value >> (8 * $i)) & 255;
    }

    public function string(): string
    {
        return pack('C*', ...$this->bytes);
    }
}
