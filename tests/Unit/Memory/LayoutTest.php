<?php

namespace Tests\Unit\Memory;

use InvalidArgumentException;
use PerryRylance\PhpDoom\Memory\Layout;
use Tests\TestCase;

class LayoutTest extends TestCase
{
    public function testTheRegionsFollowOneAnotherFromTheGuard(): void
    {
        $layout = new Layout(dataSize: 1000, stackSize: 4096, heapSize: 8192);

        $this->assertSame(Layout::GUARD, $layout->dataStart);
        $this->assertSame(Layout::GUARD + 1008, $layout->dataEnd, 'data is rounded up to a multiple of 16');
        $this->assertSame($layout->dataEnd, $layout->stackStart);
        $this->assertSame($layout->stackStart + 4096, $layout->stackTop);
        $this->assertSame($layout->stackTop, $layout->heapStart);
        $this->assertSame($layout->heapStart + 8192, $layout->heapEnd);
        $this->assertSame($layout->heapEnd, $layout->size);
    }

    public function testNoRegionContainsZero(): void
    {
        $layout = new Layout(dataSize: 16, stackSize: 16, heapSize: 16);

        $this->assertGreaterThanOrEqual(Layout::GUARD, $layout->dataStart);
    }

    public function testEveryBoundaryIsAligned(): void
    {
        $layout = new Layout(dataSize: 13, stackSize: 100, heapSize: 7);

        foreach ([$layout->dataStart, $layout->dataEnd, $layout->stackStart, $layout->stackTop, $layout->heapStart, $layout->heapEnd, $layout->size] as $address)
            $this->assertSame(0, $address % 16);
    }

    public function testTheDefaultsHoldDoomsSixMegabyteZone(): void
    {
        $layout = Layout::forData(300000);

        $this->assertGreaterThan(6 * 1024 * 1024, $layout->heapEnd - $layout->heapStart);
        $this->assertSame(0, $layout->size % 4);
    }

    public function testSizesMustBePositive(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new Layout(dataSize: -1, stackSize: 16, heapSize: 16);
    }
}
