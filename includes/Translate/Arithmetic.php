<?php

namespace PerryRylance\PhpDoom\Translate;

use PerryRylance\PhpDoom\Exceptions\TransformException;

/**
 * C's arithmetic and conversions, spelled as PHP, in the one place that knows how to keep a value in its type.
 *
 * A PHP int is 64 bits and C's are narrower, so after anything that can leave the type's range the result is wrapped
 * back, as the machine does (the reference is compiled with -fwrapv, so signed overflow wraps too). Wrapping is skipped when the
 * bounds on the operands show it can't be needed. 64-bit arithmetic that could overflow a PHP int goes through the helpers in
 * runtime/arithmetic.php, because PHP turns an overflowing int into a float.
 */
final class Arithmetic
{
    /**
     * Brings an integer expression (an unwrapped sum, say) back into the type.
     *
     * @param string $code a PHP expression, bracketed
     */
    public static function wrapCode(string $code, CType $type): string
    {
        $mask = fn(int $bits) => sprintf('(%s & 0x%X)', $code, (1 << $bits) - 1);
        $sign = fn(int $shift) => "(($code << $shift) >> $shift)";

        return match (true)
        {
            $type->kind === TypeKind::Pointer => $mask(32),
            $type->bits === 64 => $code,
            $type->signed => $sign(64 - $type->bits),
            default => $mask($type->bits)
        };
    }

    /**
     * @param array{int, int} $range what the unwrapped result can be
     */
    public static function result(string $unwrapped, CType $type, array $range): Expr
    {
        if ($range[0] >= $type->min() && $range[1] <= $type->max())
            return new Expr($unwrapped, $type, false, $range[0], $range[1]);

        return new Expr(self::wrapCode($unwrapped, $type), $type, false, null, null, $unwrapped);
    }

    /**
     * C's conversion of a value to another type.
     */
    public static function convert(Expr $e, CType $to): Expr
    {
        $from = $e->type;

        if ($to->kind === TypeKind::Void)
            return new Expr($e->code, $to);

        if ($from->isFloat() && $to->isFloat())
            return new Expr($e->code, $to);

        // NB: A constant converts now
        if ($e->isConstant() && $to->isInteger() && $to->bits < 64 && $from->isIntLike())
            return Expr::constant(self::wrapValue($e->min, $to), $to);

        if ($from->isIntLike() && $to->isFloat())
            return new Expr('((float) ' . $e->value() . ')', $to);

        if ($from->isFloat() && $to->isInteger())
        {
            // NB: Truncation towards zero, as C and PHP both do. Out of range is undefined in C and the guarded callers don't rely on it
            $truncated = new Expr('((int) ' . $e->code . ')', CType::int(64, true));

            return self::convert($truncated, $to);
        }

        if ($from->isIntLike() && $to->isIntLike())
        {
            if ($e->isBool || ($e->min >= $to->min() && $e->max <= $to->max()))
                return new Expr($e->value(), $to, false, $e->isBool ? 0 : $e->min, $e->isBool ? 1 : $e->max);

            return new Expr(self::wrapCode($e->value(), $to), $to, false, null, null, $e->value());
        }

        throw new TransformException("Can't convert $from->text to $to->text");
    }

    /**
     * A value as a condition: true if it is not zero.
     */
    public static function toBool(Expr $e): Expr
    {
        if ($e->isBool)
            return $e;

        if ($e->isConstant())
            return new Expr($e->min !== 0 ? 'true' : 'false', CType::int(32, true), true);

        $zero = $e->type->isFloat() ? '0.0' : '0';

        return new Expr("($e->code != $zero)", CType::int(32, true), true);
    }

    /**
     * @param string $op a C binary operator other than the logical ones and assignment
     * @param CType $type the type the operation is done in: for the arithmetic and bitwise ones the result's too
     */
    public static function binary(string $op, Expr $a, Expr $b, CType $type): Expr
    {
        if ($type->isFloat() && in_array($op, ['+', '-', '*', '/'], true))
            return new Expr($op === '/' ? "fdiv($a->code, $b->code)" : "($a->code $op $b->code)", $type);

        if (in_array($op, ['<', '<=', '>', '>=', '==', '!='], true))
            return self::compare($op, $a, $b);

        if (!$type->isInteger())
            throw new TransformException("Can't do $op on $type->text");

        $folded = self::fold($op, $a, $b, $type);

        if ($folded !== null)
            return $folded;

        $x = $a->value();
        $y = $b->value();

        switch ($op)
        {
            case '+':
                return self::addOrSub('+', $a, $b, $type, Interval::add($a->min, $a->max, $b->min, $b->max), 'add64');

            case '-':
                return self::addOrSub('-', $a, $b, $type, Interval::sub($a->min, $a->max, $b->min, $b->max), 'sub64');

            case '*':
                return self::addOrSub('*', $a, $b, $type, Interval::mul($a->min, $a->max, $b->min, $b->max), 'mul64');

            case '/':
                // NB: INT_MIN / -1 is the one result out of range, and traps on the machine, so it isn't one a program has
                return new Expr("intdiv($x, $y)", $type);

            case '%':
                return new Expr("($x % $y)", $type);

            case '&':
                return self::bitwise($a, $b, $type);

            case '|':
            case '^':
                return new Expr("($x $op $y)", $type);

            case '<<':
                $count = $b->isConstant() ? $b->min : null;
                $range = $count === null ? null : Interval::shl($a->min, $a->max, $count);

                if ($type->bits === 64 && $range === null)
                    return new Expr("shl64($x, $y)", $type);

                return self::result("($x << $y)", $type, $range ?? [PHP_INT_MIN, PHP_INT_MAX]);

            case '>>':
                return new Expr("($x >> $y)", $type);
        }

        throw new TransformException("Unknown operator $op");
    }

    /**
     * An operation on two constants is done now, with the wrapping of the type, as the compiler does.
     */
    private static function fold(string $op, Expr $a, Expr $b, CType $type): ?Expr
    {
        if (!$a->isConstant() || !$b->isConstant() || $type->bits === 64 || !in_array($op, ['+', '-', '*', '&', '|', '^', '<<', '>>'], true))
            return null;

        $x = $a->min;
        $y = $b->min;

        if ($op === '<<' || $op === '>>')
        {
            if ($y < 0 || $y >= $type->bits)
                return null;
        }

        $value = match ($op)
        {
            '+' => $x + $y,
            '-' => $x - $y,
            '*' => $x * $y,
            '&' => $x & $y,
            '|' => $x | $y,
            '^' => $x ^ $y,
            '<<' => $x << $y,
            default => $x >> $y
        };

        // NB: Two 32-bit values' product fits an int, so $value is an int here
        return Expr::constant(self::wrapValue((int) $value, $type), $type);
    }

    /**
     * The same wrapping as wrapCode() does at run time, done to a number now.
     */
    public static function wrapValue(int $value, CType $type): int
    {
        if ($type->bits === 64)
            return $value;

        $mask = (1 << $type->bits) - 1;
        $value &= $mask;

        return $type->signed && $value > $type->max() ? $value - $mask - 1 : $value;
    }

    /**
     * @param array{int, int}|null $range null if the result can't be held in a PHP int
     */
    private static function addOrSub(string $op, Expr $a, Expr $b, CType $type, ?array $range, string $helper): Expr
    {
        if ($range === null)
        {
            // NB: Only the product of two unsigned 32-bit values, and 64-bit operands, can overflow a PHP int
            if ($type->bits === 32 && $op === '*')
                return new Expr("mul32u({$a->value()}, {$b->value()})", $type);

            if ($type->bits !== 64)
                throw new TransformException("Can't bound $op of $type->text values");

            return new Expr("$helper({$a->value()}, {$b->value()})", $type);
        }

        return self::result('(' . $a->value() . " $op " . $b->value() . ')', $type, $range);
    }

    /**
     * `x & mask` only looks at the low bits of x, which wrapping doesn't change, so x needn't be wrapped first.
     */
    private static function bitwise(Expr $a, Expr $b, CType $type): Expr
    {
        foreach ([[$a, $b], [$b, $a]] as [$value, $mask])
        {
            if ($mask->isConstant() && $mask->min >= 0 && $mask->min <= 0xFFFFFFFF && $value->unwrapped !== null && $type->bits <= 32)
            {
                $other = $value === $a ? $b : $a;
                $code = $value === $a ? "($value->unwrapped & {$other->value()})" : "({$other->value()} & $value->unwrapped)";

                return new Expr($code, $type, false, 0, $mask->min);
            }
        }

        $max = null;

        if ($b->isConstant() && $b->min >= 0)
            $max = $b->min;
        else if ($a->isConstant() && $a->min >= 0)
            $max = $a->min;

        return new Expr('(' . $a->value() . ' & ' . $b->value() . ')', $type, false, $max === null ? null : 0, $max);
    }

    private static function compare(string $op, Expr $a, Expr $b): Expr
    {
        $float = $a->type->isFloat();
        $php = match ($op)
        {
            '==' => $float ? '==' : '===',
            '!=' => $float ? '!=' : '!==',
            default => $op
        };

        return new Expr('(' . $a->value() . " $php " . $b->value() . ')', CType::int(32, true), true);
    }

    public static function negate(Expr $a, CType $type): Expr
    {
        if ($type->isFloat())
            return new Expr("(-$a->code)", $type);

        if ($type->bits === 64 && $a->min === PHP_INT_MIN)
            return new Expr("neg64({$a->value()})", $type);

        return self::result('(-' . $a->value() . ')', $type, [-$a->max, -$a->min]);
    }

    public static function complement(Expr $a, CType $type): Expr
    {
        if ($type->signed)
            return new Expr('(~' . $a->value() . ')', $type);

        return new Expr(self::wrapCode('(~' . $a->value() . ')', $type), $type);
    }
}
