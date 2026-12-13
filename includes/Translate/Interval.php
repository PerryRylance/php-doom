<?php

namespace PerryRylance\PhpDoom\Translate;

/**
 * Bounds on arithmetic, in PHP's own 64-bit ints. Each returns null if the result could leave a PHP int, which then
 * can't be computed with plain operators at all (PHP turns an overflowing int into a float).
 */
final class Interval
{
    /**
     * @return array{int, int}|null
     */
    public static function add(int $aMin, int $aMax, int $bMin, int $bMax): ?array
    {
        $lo = self::plus($aMin, $bMin);
        $hi = self::plus($aMax, $bMax);

        return is_int($lo) && is_int($hi) ? [$lo, $hi] : null;
    }

    /**
     * @return array{int, int}|null
     */
    public static function sub(int $aMin, int $aMax, int $bMin, int $bMax): ?array
    {
        $lo = self::minus($aMin, $bMax);
        $hi = self::minus($aMax, $bMin);

        return is_int($lo) && is_int($hi) ? [$lo, $hi] : null;
    }

    /**
     * @return array{int, int}|null
     */
    public static function mul(int $aMin, int $aMax, int $bMin, int $bMax): ?array
    {
        $products = [self::times($aMin, $bMin), self::times($aMin, $bMax), self::times($aMax, $bMin), self::times($aMax, $bMax)];
        $ints = [];

        foreach ($products as $product)
        {
            if (!is_int($product))
                return null;

            $ints []= $product;
        }

        return [min(...$ints), max(...$ints)];
    }

    /**
     * @return array{int, int}|null
     */
    public static function shl(int $aMin, int $aMax, int $count): ?array
    {
        if ($count < 0 || $count > 62)
            return null;

        return self::mul($aMin, $aMax, 1 << $count, 1 << $count);
    }

    // NB: PHP turns an int that overflows into a float, which is how an overflow is seen. These say so in their types,
    // because the analyser takes int + int to be an int

    private static function plus(int $a, int $b): int|float // @phpstan-ignore return.unusedType
    {
        return $a + $b;
    }

    private static function minus(int $a, int $b): int|float // @phpstan-ignore return.unusedType
    {
        return $a - $b;
    }

    private static function times(int $a, int $b): int|float // @phpstan-ignore return.unusedType
    {
        return $a * $b;
    }
}
