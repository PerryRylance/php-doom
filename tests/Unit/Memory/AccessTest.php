<?php

namespace Tests\Unit\Memory;

use Closure;
use InvalidArgumentException;
use PerryRylance\PhpDoom\Memory\Access;
use PerryRylance\PhpDoom\Memory\Memory;
use Tests\TestCase;

/**
 * Access spells the memory operations as PHP for the emitter to inline. These tests run that PHP, as a function
 * that binds the memory with `global $M;` like generated code does, and check it against the byte model.
 */
class AccessTest extends TestCase
{
    private const SIZE = 64;

    private const VALUES = [0, 1, -1, 127, 128, 255, 256, -128, 32767, 32768, 65535, -32768, 0x7FFFFFFF, 0x80000000, 0xFFFFFFFF, -0x80000000, 0x123456789ABC];

    private function memory(int $seed = 7): Memory
    {
        $memory = new Memory(self::SIZE, 0);
        $memory->writeBytes(0, ByteModel::random(self::SIZE, $seed)->string());

        return $memory;
    }

    private function reader(string $expression): Closure
    {
        $closure = eval('return function (int $p) { ' . Access::prologue() . ' return ' . $expression . '; };');

        $this->assertInstanceOf(Closure::class, $closure);

        return $closure;
    }

    private function writer(string $statement): Closure
    {
        $closure = eval('return function (int $p, int $v) { ' . Access::prologue() . ' ' . $statement . ' };');

        $this->assertInstanceOf(Closure::class, $closure);

        return $closure;
    }

    /**
     * @param callable(string): string $spell
     * @param callable(int): bool $valid which addresses the form is for
     */
    private function assertReads(callable $spell, int $width, bool $signed, callable $valid): void
    {
        $memory = $this->memory();
        $model = ByteModel::random(self::SIZE, 7);
        $read = $this->reader($spell('$p'));

        $tested = 0;

        for ($p = 0; $p + $width <= self::SIZE; $p++)
        {
            if (!$valid($p))
                continue;

            $this->assertSame($model->read($p, $width, $signed), $read($p), "at $p");
            $tested++;
        }

        $this->assertGreaterThan(0, $tested);
    }

    /**
     * @param callable(string, string): string $spell
     * @param callable(int): bool $valid
     */
    private function assertWrites(callable $spell, int $width, callable $valid): void
    {
        $tested = 0;

        for ($p = 0; $p + $width <= self::SIZE; $p++)
        {
            if (!$valid($p))
                continue;

            $write = $this->writer($spell('$p', '$v'));

            foreach (self::VALUES as $value)
            {
                $memory = $this->memory();
                $model = ByteModel::random(self::SIZE, 7);

                $write($p, $value);
                $model->write($p, $width, $value);

                $this->assertSame($model->string(), $memory->readBytes(0, self::SIZE), "write $value at $p");

                foreach ($memory->cells() as $i => $cell)
                    $this->assertTrue($cell >= -0x80000000 && $cell <= 0x7FFFFFFF, "cell $i is $cell after writing $value at $p");

                $tested++;
            }
        }

        $this->assertGreaterThan(0, $tested);
    }

    public function testTheBindingIsGlobalM(): void
    {
        $this->assertSame('global $M;', Access::prologue());
    }

    public function testByteReads(): void
    {
        $this->assertReads(Access::read8u(...), 1, false, fn() => true);
        $this->assertReads(Access::read8s(...), 1, true, fn() => true);
    }

    public function testByteWrites(): void
    {
        $this->assertWrites(fn(string $p, string $v) => Access::write8($p, $v), 1, fn() => true);
    }

    public function testAlignedHalfWords(): void
    {
        $even = fn(int $p) => $p % 2 === 0;

        $this->assertReads(Access::read16u(...), 2, false, $even);
        $this->assertReads(Access::read16s(...), 2, true, $even);
        $this->assertWrites(fn(string $p, string $v) => Access::write16($p, $v), 2, $even);
    }

    public function testAlignedWords(): void
    {
        $aligned = fn(int $p) => $p % 4 === 0;

        $this->assertReads(Access::read32s(...), 4, true, $aligned);
        $this->assertReads(Access::read32u(...), 4, false, $aligned);
        $this->assertWrites(fn(string $p, string $v) => Access::write32($p, $v), 4, $aligned);
    }

    public function testHalfWordsAtAnyAddress(): void
    {
        $this->assertReads(Access::read16uAny(...), 2, false, fn() => true);
        $this->assertReads(Access::read16sAny(...), 2, true, fn() => true);
        $this->assertWrites(fn(string $p, string $v) => Access::write16Any($p, $v), 2, fn() => true);
    }

    public function testWordsAtAnyAddress(): void
    {
        $this->assertReads(Access::read32sAny(...), 4, true, fn() => true);
        $this->assertReads(Access::read32uAny(...), 4, false, fn() => true);
        $this->assertWrites(fn(string $p, string $v) => Access::write32Any($p, $v), 4, fn() => true);
    }

    public function testAnyAddressFormsAreCorrectForAlignedAddressesToo(): void
    {
        $this->assertReads(Access::read32sAny(...), 4, true, fn(int $p) => $p % 4 === 0);
        $this->assertWrites(fn(string $p, string $v) => Access::write32Any($p, $v), 4, fn(int $p) => $p % 4 === 0);
    }

    public function testAnExpressionForAnAddressOrValueIsBracketed(): void
    {
        // NB: Without brackets, $a + 1 >> 2 is $a + (1 >> 2)
        $memory = $this->memory();
        $model = ByteModel::random(self::SIZE, 7);

        $read = eval('return function (int $a) { ' . Access::prologue() . ' return ' . Access::read32s('$a + 4') . '; };');
        $this->assertInstanceOf(Closure::class, $read);

        $this->assertSame($model->read(12, 4, true), $read(8));

        $write = eval('return function (int $a, int $b) { ' . Access::prologue() . ' ' . Access::write32('$a + 4', '$b + 1') . ' };');
        $this->assertInstanceOf(Closure::class, $write);

        $write(8, 41);

        $this->assertSame(42, $memory->read32s(12));
    }

    public function testFormsThatUseTheAddressMoreThanOnceWantSomethingSimple(): void
    {
        $this->expectException(InvalidArgumentException::class);

        Access::read8u('$a + 1');
    }

    public function testALiteralAddressIsSimple(): void
    {
        $memory = $this->memory();
        $model = ByteModel::random(self::SIZE, 7);

        $read = eval('return function () { ' . Access::prologue() . ' return ' . Access::read8u('13') . '; };');
        $this->assertInstanceOf(Closure::class, $read);

        $this->assertSame($model->read(13, 1, false), $read());
    }

    public function testTwoWritesInOneFunctionNeedDifferentTemporaries(): void
    {
        $memory = new Memory(self::SIZE, 0);

        $write = eval('return function (int $p, int $q) { ' . Access::prologue() . ' ' . Access::write8('$p', '1', 'a') . ' ' . Access::write8('$q', '2', 'b') . ' };');

        $this->assertInstanceOf(Closure::class, $write);

        $write(5, 6);

        $this->assertSame([1, 2], [$memory->read8u(5), $memory->read8u(6)]);

        $source = Access::write8('$p', '1', 'a');

        $this->assertStringContainsString('$ai', $source);
        $this->assertStringNotContainsString('$_i', $source);
    }
}
