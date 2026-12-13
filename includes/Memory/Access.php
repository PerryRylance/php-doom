<?php

namespace PerryRylance\PhpDoom\Memory;

use InvalidArgumentException;

/**
 * How the translator spells a memory access as PHP, inlined where the C was. These are the forms that were
 * measured (see "Memory representation" in docs/CONVENTIONS.md), and they are tested against the byte model
 * in the tests, so this is the one place that knows how a word array is read and written.
 *
 * A function that touches memory starts with prologue() and then uses these:
 *
 *     global $M;
 *     $x = <read32s('$p')>;
 *     <write32('$q', '$x + 1')>;
 *
 * Reads are expressions. Writes are statements, with a trailing semicolon where one is needed. Addresses are
 * byte addresses. Cells are signed 32-bit, so every write canonicalises, and an unsigned read masks.
 *
 * The addresses of the forms that look at them more than once must be a plain variable or a number, because
 * the emitter would otherwise evaluate an expression several times: assign it to a temporary first. The others
 * accept any expression, and bracket it.
 *
 * Forms without 'Any' need the address aligned to the width, so for a field at a known offset in a struct
 * that is known to be aligned. Forms with 'Any' work at any address, which a pointer from a cast may be.
 * Writes that need temporaries take a prefix for their names, so that two can be in one function.
 */
final class Access
{
    public static function prologue(): string
    {
        return 'global $M;';
    }

    public static function read8u(string $p): string
    {
        $p = self::simple($p);

        return "((\$M[$p >> 2] >> (($p & 3) << 3)) & 255)";
    }

    public static function read8s(string $p): string
    {
        $p = self::simple($p);

        return "(((\$M[$p >> 2] >> (($p & 3) << 3)) << 56) >> 56)";
    }

    public static function write8(string $p, string $v, string $temp = '_'): string
    {
        $p = self::simple($p);
        $v = self::bracket($v);

        return "{ \${$temp}i = $p >> 2; \${$temp}s = ($p & 3) << 3; \$M[\${$temp}i] = (((\$M[\${$temp}i] & ~(255 << \${$temp}s)) | (($v & 255) << \${$temp}s)) << 32) >> 32; }";
    }

    public static function read16u(string $p): string
    {
        $p = self::simple($p);

        return "((\$M[$p >> 2] >> (($p & 2) << 3)) & 0xFFFF)";
    }

    public static function read16s(string $p): string
    {
        $p = self::simple($p);

        return "(((\$M[$p >> 2] >> (($p & 2) << 3)) << 48) >> 48)";
    }

    public static function write16(string $p, string $v, string $temp = '_'): string
    {
        $p = self::simple($p);
        $v = self::bracket($v);

        return "{ \${$temp}i = $p >> 2; \${$temp}s = ($p & 2) << 3; \$M[\${$temp}i] = (((\$M[\${$temp}i] & ~(0xFFFF << \${$temp}s)) | (($v & 0xFFFF) << \${$temp}s)) << 32) >> 32; }";
    }

    public static function read32s(string $p): string
    {
        $p = self::bracket($p);

        return "\$M[$p >> 2]";
    }

    public static function read32u(string $p): string
    {
        $p = self::bracket($p);

        return "(\$M[$p >> 2] & 0xFFFFFFFF)";
    }

    public static function write32(string $p, string $v): string
    {
        $p = self::bracket($p);
        $v = self::bracket($v);

        return "\$M[$p >> 2] = ($v << 32) >> 32;";
    }

    public static function read16uAny(string $p): string
    {
        $p = self::simple($p);

        return "(($p & 3) === 3 ? (((\$M[$p >> 2] >> 24) & 255) | ((\$M[($p >> 2) + 1] & 255) << 8)) : ((\$M[$p >> 2] >> (($p & 3) << 3)) & 0xFFFF))";
    }

    public static function read16sAny(string $p): string
    {
        return '(' . self::read16uAny($p) . ' << 48) >> 48';
    }

    public static function write16Any(string $p, string $v, string $temp = '_'): string
    {
        $p = self::simple($p);
        $v = self::bracket($v);

        $i = "\${$temp}i";
        $s = "\${$temp}s";
        $w = "\${$temp}v";

        return "{ $i = $p >> 2; $s = ($p & 3) << 3; $w = $v & 0xFFFF; "
            . "if ($s === 24) { \$M[$i] = (((\$M[$i] & 0xFFFFFF) | (($w & 255) << 24)) << 32) >> 32; \$M[$i + 1] = (((\$M[$i + 1] & ~255) | ($w >> 8)) << 32) >> 32; } "
            . "else { \$M[$i] = (((\$M[$i] & ~(0xFFFF << $s)) | ($w << $s)) << 32) >> 32; } }";
    }

    public static function read32sAny(string $p): string
    {
        $p = self::simple($p);

        return "(($p & 3) === 0 ? \$M[$p >> 2] : (((((\$M[$p >> 2] >> (($p & 3) << 3)) & (0xFFFFFFFF >> (($p & 3) << 3))) | (\$M[($p >> 2) + 1] << (32 - (($p & 3) << 3)))) << 32) >> 32))";
    }

    public static function read32uAny(string $p): string
    {
        return '(' . self::read32sAny($p) . ' & 0xFFFFFFFF)';
    }

    public static function write32Any(string $p, string $v, string $temp = '_'): string
    {
        $p = self::simple($p);
        $v = self::bracket($v);

        $i = "\${$temp}i";
        $s = "\${$temp}s";
        $w = "\${$temp}v";

        return "{ $i = $p >> 2; $s = ($p & 3) << 3; $w = $v & 0xFFFFFFFF; "
            . "if ($s === 0) { \$M[$i] = ($w << 32) >> 32; } "
            . "else { \$M[$i] = (((\$M[$i] & ~(0xFFFFFFFF << $s)) | ($w << $s)) << 32) >> 32; "
            . "\$M[$i + 1] = (((\$M[$i + 1] & ~(0xFFFFFFFF >> (32 - $s))) | ($w >> (32 - $s))) << 32) >> 32; } }";
    }

    /**
     * A plain variable or a number, which can be written into the code several times.
     */
    private static function simple(string $expression): string
    {
        if (preg_match('/^(\$[A-Za-z_][A-Za-z0-9_]*|-?\d+|0x[0-9A-Fa-f]+)$/', $expression) !== 1)
            throw new InvalidArgumentException("'$expression' is used more than once, so it must be a variable or a number. Assign it to a temporary first.");

        return $expression;
    }

    /**
     * Anything, bracketed unless it is simple, so that it can't be torn apart by the operators around it.
     */
    private static function bracket(string $expression): string
    {
        return preg_match('/^(\$[A-Za-z_][A-Za-z0-9_]*|-?\d+|0x[0-9A-Fa-f]+)$/', $expression) === 1 ? $expression : "($expression)";
    }
}
