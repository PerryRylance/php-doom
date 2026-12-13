<?php

// Memory operations the translated code calls where the inline forms don't fit: a store used for its value, and the copy of
// a struct. They work on the emulated memory `$M` (see includes/Memory/Access.php for the forms and why they are shaped as they are).
//
// Hand-written. Tested against the compiler's own results (tests/Unit/Translate/MemorySemanticsTest.php).

namespace Doom;

/**
 * Stores a byte and gives back what was stored (0 to 255).
 */
function store8(int $address, int $value): int
{
    global $M;
    /** @var array<int, int> $M */

    $index = $address >> 2;
    $shift = ($address & 3) << 3;
    $M[$index] = (((int) $M[$index] & ~(255 << $shift)) | (($value & 255) << $shift)) << 32 >> 32;

    return $value & 255;
}

/**
 * Stores a halfword and gives back what was stored (0 to 65535).
 */
function store16(int $address, int $value): int
{
    global $M;
    /** @var array<int, int> $M */

    $index = $address >> 2;
    $shift = ($address & 2) << 3;
    $M[$index] = (((int) $M[$index] & ~(0xFFFF << $shift)) | (($value & 0xFFFF) << $shift)) << 32 >> 32;

    return $value & 0xFFFF;
}

/**
 * A struct assigned to another: its bytes, whatever the alignment.
 */
function memcopy(int $to, int $from, int $size): void
{
    global $M;
    /** @var array<int, int> $M */

    if (($to | $from | $size) & 3)
    {
        // NB: Byte by byte, in the order that is right if they overlap, which an assignment of structs can't be
        if ($to <= $from)
            for ($i = 0; $i < $size; $i++)
                store8($to + $i, (((int) $M[($from + $i) >> 2]) >> ((($from + $i) & 3) << 3)) & 255);
        else
            for ($i = $size - 1; $i >= 0; $i--)
                store8($to + $i, (((int) $M[($from + $i) >> 2]) >> ((($from + $i) & 3) << 3)) & 255);

        return;
    }

    for ($i = 0; $i < $size >> 2; $i++)
        $M[($to >> 2) + $i] = $M[($from >> 2) + $i];
}
