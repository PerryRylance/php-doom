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

// ---------------------------------------------------------------- accesses that may not be aligned

// A pointer made by casting a char pointer to an int pointer can point anywhere. These do what x86 does with it, at any alignment,
// through Memory (which is checked, and slower than the inline forms, so they are used only where a cast says they might be needed).

function ua_read32u(int $address): int
{
    global $M;
    /** @var array<int, int> $M */

    $index = $address >> 2;
    $shift = ($address & 3) << 3;

    if ($shift === 0)
        return (int) $M[$index] & 0xFFFFFFFF;

    return ((((int) $M[$index] & 0xFFFFFFFF) >> $shift) | (((int) $M[$index + 1] & 0xFFFFFFFF) << (32 - $shift))) & 0xFFFFFFFF;
}

function ua_read32s(int $address): int
{
    return ua_read32u($address) << 32 >> 32;
}

function ua_read16u(int $address): int
{
    global $M;
    /** @var array<int, int> $M */

    $index = $address >> 2;
    $shift = ($address & 3) << 3;

    // NB: At offset 3 the halfword is across two words
    if ($shift === 24)
        return ((((int) $M[$index] & 0xFFFFFFFF) >> 24) | (((int) $M[$index + 1] & 0xFF) << 8));

    return (((int) $M[$index] & 0xFFFFFFFF) >> $shift) & 0xFFFF;
}

function ua_read16s(int $address): int
{
    return ua_read16u($address) << 48 >> 48;
}

function ua_write32(int $address, int $value): void
{
    for ($i = 0; $i < 4; $i++)
        store8($address + $i, $value >> ($i * 8));
}

function ua_write16(int $address, int $value): void
{
    store8($address, $value);
    store8($address + 1, $value >> 8);
}

/**
 * Stores and gives back what was stored, as an unsigned value of the width.
 */
function ua_store32(int $address, int $value): int
{
    ua_write32($address, $value);

    return $value & 0xFFFFFFFF;
}

function ua_store16(int $address, int $value): int
{
    ua_write16($address, $value);

    return $value & 0xFFFF;
}

// ---------------------------------------------------------------- finding accesses that are not aligned

/**
 * What a translation made with PHPDOOM_CHECK_ALIGN=1 puts round the address of every 32-bit access that isn't known to be loose:
 * it gives the address back, or stops the run at the first one that isn't aligned, with the function that made it.
 */
function align4(int $address): int
{
    if (($address & 3) !== 0)
        throw new \RuntimeException(\sprintf('A 32-bit access at 0x%X, which is not aligned (from %s)', $address, debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 2)[1]['function'] ?? '?'));

    return $address;
}

function align2(int $address): int
{
    if (($address & 1) !== 0)
        throw new \RuntimeException(\sprintf('A 16-bit access at 0x%X, which is not aligned (from %s)', $address, debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 2)[1]['function'] ?? '?'));

    return $address;
}
