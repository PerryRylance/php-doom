<?php

namespace Tests\Unit\Memory;

use InvalidArgumentException;
use PerryRylance\PhpDoom\Memory\DataSegment;
use PerryRylance\PhpDoom\Memory\Layout;
use PerryRylance\PhpDoom\Memory\Memory;
use Tests\TestCase;

class DataSegmentTest extends TestCase
{
    public function testItStartsAfterTheGuard(): void
    {
        $segment = new DataSegment();

        $this->assertSame(Layout::GUARD, $segment->reserve(4));
    }

    public function testReservationsDoNotOverlapAndAreAligned(): void
    {
        $segment = new DataSegment();

        $a = $segment->reserve(3);
        $b = $segment->reserve(8, 8);
        $c = $segment->reserve(4);
        $d = $segment->reserve(1, 1);

        $this->assertSame(0, $b % 8);
        $this->assertSame(0, $c % 4);
        $this->assertGreaterThanOrEqual($a + 3, $b);
        $this->assertGreaterThanOrEqual($b + 8, $c);
        $this->assertGreaterThanOrEqual($c + 4, $d);
    }

    public function testSizeIsWhatHasBeenUsedRoundedUp(): void
    {
        $segment = new DataSegment();

        $segment->reserve(5);

        $this->assertSame(16, $segment->size());
        $this->assertSame(Layout::GUARD + 16, $segment->end());
    }

    public function testAStringLiteralIsNulTerminatedAndAddressable(): void
    {
        $segment = new DataSegment();

        $address = $segment->string('hello');

        $memory = new Memory(Layout::forData($segment->size())->size);
        $memory->writeBytes(Layout::GUARD, $segment->image());

        $this->assertSame('hello', $memory->readCString($address));
        $this->assertSame(0, $memory->read8u($address + 5));
    }

    public function testTheSameLiteralHasOneAddress(): void
    {
        $segment = new DataSegment();

        $a = $segment->string('DOOM');
        $b = $segment->string('E1M1');

        $this->assertSame($a, $segment->string('DOOM'));
        $this->assertNotSame($a, $b);
    }

    public function testTheEmptyStringIsAString(): void
    {
        $segment = new DataSegment();

        $address = $segment->string('');

        $this->assertGreaterThanOrEqual(Layout::GUARD, $address);
        $this->assertSame("\0", substr($segment->image(), $address - Layout::GUARD, 1));
    }

    public function testAStringWithANulInItIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new DataSegment())->string("a\0b");
    }

    public function testInitialBytesAreWhereTheyWereSet(): void
    {
        $segment = new DataSegment();

        $segment->reserve(3);
        $address = $segment->reserve(8, 4);
        $segment->set($address, "\x01\x02\x03\x04\xFF\xFE\xFD\xFC");

        $image = $segment->image();

        $this->assertSame("\x01\x02\x03\x04\xFF\xFE\xFD\xFC", substr($image, $address - Layout::GUARD, 8));
    }

    public function testSettingBytesOutsideAReservationIsAnError(): void
    {
        $segment = new DataSegment();

        $address = $segment->reserve(4);

        $this->expectException(InvalidArgumentException::class);

        $segment->set($address + 2, 'abcd');
    }

    public function testTheImageIsWholeWordsAndSizedToMatch(): void
    {
        $segment = new DataSegment();

        $segment->string('abc');
        $segment->reserve(1);

        $this->assertSame(0, strlen($segment->image()) % 4);
        $this->assertSame($segment->size(), strlen($segment->image()));
    }

    public function testUnsetBytesAreZero(): void
    {
        $segment = new DataSegment();

        $address = $segment->reserve(8);

        $this->assertSame(str_repeat("\0", 8), substr($segment->image(), $address - Layout::GUARD, 8));
    }
}
