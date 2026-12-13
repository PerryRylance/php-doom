<?php

// The 64-bit arithmetic the translator can't spell with PHP's operators, because PHP turns an int that overflows into
// a float. Generated code only calls these when it can't show that the operation stays in range.
//
// Hand-written. Tested against the compiler's own results (tests/Unit/Translate/SemanticsTest.php).

namespace Doom;

function add64(int $a, int $b): int
{
    $sum = plus($a, $b);

    if (is_int($sum))
        return $sum;

    $low = ($a & 0xFFFFFFFF) + ($b & 0xFFFFFFFF);

    return ((($a >> 32) + ($b >> 32) + ($low >> 32)) << 32) | ($low & 0xFFFFFFFF);
}

function neg64(int $a): int
{
    return $a === PHP_INT_MIN ? PHP_INT_MIN : -$a;
}

function sub64(int $a, int $b): int
{
    $difference = minus($a, $b);

    return is_int($difference) ? $difference : add64($a, neg64($b));
}

function mul64(int $a, int $b): int
{
    $product = times($a, $b);

    if (is_int($product))
        return $product;

    // NB: modulo 2^64: al*bl in full, and only the low half of the cross terms
    $al = $a & 0xFFFFFFFF;
    $bl = $b & 0xFFFFFFFF;
    $cross = ((($a >> 32) * $bl & 0xFFFFFFFF) + ($al * ($b >> 32) & 0xFFFFFFFF)) & 0xFFFFFFFF;

    $p0 = $al * ($bl & 0xFFFF);
    $p1 = $al * ($bl >> 16);

    return add64(add64($p0, $p1 << 16), $cross << 32);
}

function shl64(int $a, int $count): int
{
    return $a << $count;
}

/**
 * The low 32 bits of the product of two unsigned 32-bit values, whose full product can be 2^64.
 */
function mul32u(int $a, int $b): int
{
    return (($a & 0xFFFF) * $b + ((($a >> 16) * $b & 0xFFFF) << 16)) & 0xFFFFFFFF;
}

// NB: An int that overflows becomes a float, which is how an overflow is seen. These say so in their types, because the
// analyser takes int + int to be an int

function plus(int $a, int $b): int|float // @phpstan-ignore return.unusedType
{
    return $a + $b;
}

function minus(int $a, int $b): int|float // @phpstan-ignore return.unusedType
{
    return $a - $b;
}

function times(int $a, int $b): int|float // @phpstan-ignore return.unusedType
{
    return $a * $b;
}
