<?php

namespace Tests\Unit\Memory;

use InvalidArgumentException;
use PerryRylance\PhpDoom\Memory\Memory;
use PerryRylance\PhpDoom\Memory\MemoryException;
use Tests\TestCase;

class MemoryTest extends TestCase
{
    private const SIZE = 64;

    /** Values that are awkward for a 32-bit cell in a 64-bit int, including ones too big to fit */
    private const VALUES = [0, 1, -1, 2, 127, 128, 129, 255, 256, -128, -129, 32767, 32768, 65535, 65536, -32768, 0x7FFFFFFF, 0x80000000, 0xFFFFFFFF, 0x100000000, -0x80000000, 0x123456789ABC];

    private function memory(int $seed = 1): Memory
    {
        $memory = new Memory(self::SIZE, 0);
        $model = ByteModel::random(self::SIZE, $seed);

        $memory->writeBytes(0, $model->string());

        return $memory;
    }

    private function model(int $seed = 1): ByteModel
    {
        return ByteModel::random(self::SIZE, $seed);
    }

    private function assertSameAsModel(ByteModel $model, Memory $memory, string $message = ''): void
    {
        $this->assertSame($model->string(), $memory->readBytes(0, self::SIZE), $message);

        foreach ($memory->cells() as $i => $cell)
            $this->assertTrue($cell >= -0x80000000 && $cell <= 0x7FFFFFFF, "Cell $i holds $cell, which isn't a signed 32-bit value. $message");
    }

    public function testItStartsZeroed(): void
    {
        $memory = new Memory(self::SIZE, 0);

        $this->assertSame(str_repeat("\0", self::SIZE), $memory->readBytes(0, self::SIZE));
        $this->assertSame(self::SIZE, $memory->size);
    }

    public function testTheSizeMustBeWholeWords(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new Memory(62, 0);
    }

    public function testTheGuardMustFitInsideIt(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new Memory(64, 128);
    }

    public function testReadsAtEveryAlignmentMatchTheByteModel(): void
    {
        $memory = $this->memory();
        $model = $this->model();

        for ($p = 0; $p < self::SIZE; $p++)
        {
            $this->assertSame($model->read($p, 1, false), $memory->read8u($p), "read8u $p");
            $this->assertSame($model->read($p, 1, true), $memory->read8s($p), "read8s $p");
        }

        for ($p = 0; $p + 2 <= self::SIZE; $p++)
        {
            $this->assertSame($model->read($p, 2, false), $memory->read16u($p), "read16u $p");
            $this->assertSame($model->read($p, 2, true), $memory->read16s($p), "read16s $p");
        }

        for ($p = 0; $p + 4 <= self::SIZE; $p++)
        {
            $this->assertSame($model->read($p, 4, false), $memory->read32u($p), "read32u $p");
            $this->assertSame($model->read($p, 4, true), $memory->read32s($p), "read32s $p");
        }
    }

    public function testWritesAtEveryAlignmentMatchTheByteModelAndLeaveTheRestAlone(): void
    {
        foreach ([[1, 'write8', 1], [2, 'write16', 2], [4, 'write32', 4]] as [$width, $method, $_])
            for ($p = 0; $p + $width <= self::SIZE; $p++)
                foreach (self::VALUES as $value)
                {
                    $memory = $this->memory();
                    $model = $this->model();

                    $memory->$method($p, $value);
                    $model->write($p, $width, $value);

                    $this->assertSameAsModel($model, $memory, "$method($p, $value)");
                }
    }

    public function testAWriteIsReadBackTruncatedToItsWidth(): void
    {
        $memory = new Memory(self::SIZE, 0);

        $memory->write8(5, 0x1FF);
        $this->assertSame(255, $memory->read8u(5));
        $this->assertSame(-1, $memory->read8s(5));

        $memory->write16(10, 0x12345);
        $this->assertSame(0x2345, $memory->read16u(10));

        $memory->write32(20, 0xFFFFFFFF);
        $this->assertSame(-1, $memory->read32s(20));
        $this->assertSame(0xFFFFFFFF, $memory->read32u(20));
    }

    public function testItIsLittleEndian(): void
    {
        $memory = new Memory(self::SIZE, 0);

        $memory->write32(8, 0x04030201);

        $this->assertSame([1, 2, 3, 4], [$memory->read8u(8), $memory->read8u(9), $memory->read8u(10), $memory->read8u(11)]);
    }

    public function testNothingOutsideTheMemoryCanBeTouched(): void
    {
        $memory = new Memory(self::SIZE, 0);

        foreach ([['read8u', -1], ['read8u', self::SIZE], ['read16u', self::SIZE - 1], ['read32s', self::SIZE - 3], ['read32u', -4]] as [$method, $address])
        {
            try
            {
                $memory->$method($address);

                $this->fail("$method($address) should have failed");
            }
            catch (MemoryException)
            {
                $this->addToAssertionCount(1);
            }
        }

        $this->expectException(MemoryException::class);

        $memory->write32(self::SIZE - 2, 1);
    }

    public function testTheGuardCatchesNullDereferences(): void
    {
        $memory = new Memory(8192);

        $memory->write32(Memory::GUARD, 7);

        $this->assertSame(7, $memory->read32s(Memory::GUARD));

        $this->expectException(MemoryException::class);
        $this->expectExceptionMessageMatches('/null/i');

        $memory->read32s(0);
    }

    public function testBytesRoundTripAtAnyOffsetAndLength(): void
    {
        for ($offset = 0; $offset < 9; $offset++)
            for ($length = 0; $length < 20; $length++)
            {
                $memory = $this->memory();
                $model = $this->model();

                $bytes = substr(str_repeat("\x01\xFE\x80\x7F\x00\xAB", 8), 0, $length);

                $memory->writeBytes($offset, $bytes);

                foreach (str_split($bytes) as $i => $byte)
                    $model->write($offset + $i, 1, ord($byte));

                $this->assertSameAsModel($model, $memory, "write $length at $offset");
                $this->assertSame($bytes, $memory->readBytes($offset, $length), "read $length at $offset");
            }
    }

    public function testCStrings(): void
    {
        $memory = new Memory(self::SIZE, 0);

        $memory->writeBytes(3, "DOOM\0junk");

        $this->assertSame('DOOM', $memory->readCString(3));
        $this->assertSame(4, $memory->strlen(3));
        $this->assertSame('', $memory->readCString(7));
        $this->assertSame('', $memory->readCString(0));
    }

    public function testAStringWithNoTerminatorIsAnErrorNotAnInfiniteRead(): void
    {
        $memory = new Memory(8, 0);
        $memory->writeBytes(0, 'ABCDEFGH');

        $this->expectException(MemoryException::class);

        $memory->readCString(0);
    }

    public function testMemmoveHandlesEveryOverlap(): void
    {
        foreach ([0, 1, 2, 3, 4, 7, 16] as $length)
            for ($source = 0; $source <= 20; $source += 1)
                for ($destination = 0; $destination <= 20; $destination += 1)
                {
                    $memory = $this->memory();
                    $model = $this->model();

                    $copy = array_slice($model->bytes, $source, $length);

                    foreach ($copy as $i => $byte)
                        $model->bytes[$destination + $i] = $byte;

                    $memory->memmove($destination, $source, $length);

                    $this->assertSameAsModel($model, $memory, "memmove($destination, $source, $length)");
                }
    }

    public function testMemcpyCopies(): void
    {
        $memory = $this->memory();
        $model = $this->model();

        $memory->memcpy(40, 5, 13);

        foreach (array_slice($model->bytes, 5, 13) as $i => $byte)
            $model->bytes[40 + $i] = $byte;

        $this->assertSameAsModel($model, $memory);
    }

    public function testMemset(): void
    {
        foreach ([0, 1, 3, 4, 5, 9, 16] as $length)
            foreach ([0, 1, 2, 3, 6] as $at)
                foreach ([0, 0x5A, 0xFF, 0x1FF, -1] as $byte)
                {
                    $memory = $this->memory();
                    $model = $this->model();

                    for ($i = 0; $i < $length; $i++)
                        $model->bytes[$at + $i] = $byte & 255;

                    $memory->memset($at, $byte, $length);

                    $this->assertSameAsModel($model, $memory, "memset($at, $byte, $length)");
                }
    }

    public function testMemcmpGivesTheSignOfTheFirstDifference(): void
    {
        $memory = new Memory(self::SIZE, 0);

        $memory->writeBytes(0, "abcdef");
        $memory->writeBytes(16, "abcdef");
        $memory->writeBytes(32, "abcdeg");
        $memory->writeBytes(48, "\xFFbcdef");

        $this->assertSame(0, $memory->memcmp(0, 16, 6));
        $this->assertLessThan(0, $memory->memcmp(0, 32, 6));
        $this->assertGreaterThan(0, $memory->memcmp(32, 0, 6));
        $this->assertSame(0, $memory->memcmp(0, 32, 5), 'only compares n bytes');
        $this->assertGreaterThan(0, $memory->memcmp(48, 0, 6), 'bytes compare as unsigned');
        $this->assertSame(0, $memory->memcmp(0, 32, 0));
    }

    public function testItIsTheGlobalWordArraySoGeneratedCodeCanReachItDirectly(): void
    {
        $memory = new Memory(self::SIZE, 0);

        $memory->write32(8, 0x11223344);

        /** @var array<int, int> $M */
        $M = &$GLOBALS['M'];

        $this->assertSame(0x11223344, $M[2]);

        $M[3] = -1;

        $this->assertSame(0xFFFFFFFF, $memory->read32u(12));
    }

    public function testMakingAnotherMemoryRebindsTheGlobal(): void
    {
        $first = new Memory(self::SIZE, 0);
        $first->write32(0, 5);

        $second = new Memory(self::SIZE, 0);

        /** @var array<int, int> $words */
        $words = &$GLOBALS['M'];

        $this->assertSame(0, $words[0]);

        $second->write32(0, 9);

        $this->assertSame(9, $words[0]);
        $this->assertSame(5, $first->read32s(0), 'the first is left as it was');
    }
}
