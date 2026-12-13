<?php

namespace Tests\Unit\Translate;

use PerryRylance\PhpDoom\Translate\Arithmetic;
use PerryRylance\PhpDoom\Translate\CType;
use PerryRylance\PhpDoom\Translate\Expr;
use PerryRylance\PhpDoom\Translate\Interval;
use Tests\TestCase;

class ArithmeticTest extends TestCase
{
    public function testWrapValueIsTheSameAsTheCodeItEmits(): void
    {
        foreach ([[8, true], [8, false], [16, true], [16, false], [32, true], [32, false]] as [$bits, $signed])
        {
            $type = CType::int($bits, $signed);

            foreach ([0, 1, -1, 127, 128, 255, 256, 32767, 32768, 65535, 65536, 0x7FFFFFFF, 0x80000000, 0xFFFFFFFF, 0x100000000, -0x80000000, -0x80000001, PHP_INT_MAX, PHP_INT_MIN] as $value)
            {
                $code = Arithmetic::wrapCode((string) ($value < 0 ? "($value)" : $value), $type);
                $evaluated = eval("return $code;");

                $this->assertSame($evaluated, Arithmetic::wrapValue($value, $type), "$value as " . $type->text);
                $this->assertGreaterThanOrEqual($type->min(), Arithmetic::wrapValue($value, $type));
                $this->assertLessThanOrEqual($type->max(), Arithmetic::wrapValue($value, $type));
            }
        }
    }

    public function testConstantsAreFolded(): void
    {
        $int = CType::int(32, true);

        $sum = Arithmetic::binary('+', Expr::constant(2147483647, $int), Expr::constant(1, $int), $int);

        $this->assertTrue($sum->isConstant());
        $this->assertSame(-2147483648, $sum->min, 'wraps as the compiler does');
        $this->assertSame('(-2147483648)', $sum->code);

        $shift = Arithmetic::binary('<<', Expr::constant(1, $int), Expr::constant(16, $int), $int);

        $this->assertSame('65536', $shift->code);
    }

    public function testNoWrapIsEmittedWhenTheRangeShowsItCannotBeNeeded(): void
    {
        $int = CType::int(32, true);
        $small = new Expr('$a', $int, false, 0, 100);
        $sum = Arithmetic::binary('+', $small, Expr::constant(1, $int), $int);

        $this->assertSame('($a + 1)', $sum->code);
        $this->assertSame([1, 101], [$sum->min, $sum->max]);

        $big = new Expr('$a', $int);
        $this->assertStringContainsString('<< 32', Arithmetic::binary('+', $big, Expr::constant(1, $int), $int)->code);
    }

    public function testAnAndWithAMaskDoesNotWrapWhatItMasksAnyway(): void
    {
        $int = CType::int(32, true);
        $sum = Arithmetic::binary('+', new Expr('$a', $int), Expr::constant(1, $int), $int);

        $this->assertStringContainsString('<< 32', $sum->code);

        $masked = Arithmetic::binary('&', $sum, Expr::constant(255, $int), $int);

        $this->assertSame('(($a + 1) & 255)', $masked->code);
        $this->assertSame([0, 255], [$masked->min, $masked->max]);
    }

    public function testAComparisonIsABoolAndOnlyBecomesAnIntWhenUsedAsOne(): void
    {
        $int = CType::int(32, true);
        $less = Arithmetic::binary('<', new Expr('$a', $int), new Expr('$b', $int), $int);

        $this->assertTrue($less->isBool);
        $this->assertSame('($a < $b)', $less->condition());
        $this->assertSame('(int) ($a < $b)', $less->value());
    }

    public function testUnsignedProductsThatCouldOverflowAPhpIntUseTheHelper(): void
    {
        $u = CType::int(32, false);

        $this->assertStringStartsWith('mul32u(', Arithmetic::binary('*', new Expr('$a', $u), new Expr('$b', $u), $u)->code);
    }

    public function testSixtyFourBitArithmeticThatCouldOverflowUsesTheHelpers(): void
    {
        $ll = CType::int(64, true);

        $this->assertStringStartsWith('add64(', Arithmetic::binary('+', new Expr('$a', $ll), new Expr('$b', $ll), $ll)->code);
        $this->assertStringStartsWith('mul64(', Arithmetic::binary('*', new Expr('$a', $ll), new Expr('$b', $ll), $ll)->code);
    }

    public function testAProductOfTwoThirtyTwoBitValuesInASixtyFourBitTypeIsPlain(): void
    {
        $int = CType::int(32, true);
        $ll = CType::int(64, true);

        $a = Arithmetic::convert(new Expr('$a', $int), $ll);
        $b = Arithmetic::convert(new Expr('$b', $int), $ll);

        $this->assertSame('($a * $b)', Arithmetic::binary('*', $a, $b, $ll)->code);
    }

    public function testFloatDivisionDoesNotThrowOnZero(): void
    {
        $double = CType::double();

        $this->assertStringStartsWith('fdiv(', Arithmetic::binary('/', new Expr('$a', $double), new Expr('$b', $double), $double)->code);
    }

    public function testIntervalsReportOverflowOfAPhpInt(): void
    {
        $this->assertSame([3, 7], Interval::add(1, 3, 2, 4));
        $this->assertNull(Interval::add(PHP_INT_MAX, PHP_INT_MAX, 1, 1));
        $this->assertNull(Interval::mul(PHP_INT_MAX, PHP_INT_MAX, 2, 2));
        $this->assertSame([-8, 8], Interval::mul(-2, 2, -3, 4));
        $this->assertNull(Interval::sub(PHP_INT_MIN, PHP_INT_MIN, 1, 1));
        $this->assertSame([1 << 40, 3 << 40], Interval::shl(1, 3, 40));
        $this->assertNull(Interval::shl(1, 3, 63));
    }

    public function testNegatingTheMostNegativeNumberWraps(): void
    {
        $int = CType::int(32, true);
        $negated = Arithmetic::negate(new Expr('$a', $int), $int);

        $this->assertStringContainsString('<< 32', $negated->code);
        $this->assertSame(-2147483648, eval('return ' . str_replace('$a', '(-2147483648)', $negated->code) . ';'));
    }
}
