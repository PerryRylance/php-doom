<?php

namespace Tests\Unit\Memory;

use PerryRylance\PhpDoom\Memory\BumpAllocator;
use Tests\TestCase;

class BumpAllocatorTest extends TestCase
{
    public function testAllocationsAreAlignedAndDoNotOverlap(): void
    {
        $heap = new BumpAllocator(4096, 4096 + 1024);

        $a = $heap->allocate(10);
        $b = $heap->allocate(1);
        $c = $heap->allocate(100, 16);

        $this->assertSame(4096, $a);
        $this->assertSame(0, $b % 8);
        $this->assertSame(0, $c % 16);
        $this->assertGreaterThanOrEqual($a + 10, $b);
        $this->assertGreaterThanOrEqual($b + 1, $c);
    }

    public function testRunningOutGivesNullLikeMalloc(): void
    {
        $heap = new BumpAllocator(4096, 4096 + 64);

        $this->assertNotSame(0, $heap->allocate(60));
        $this->assertSame(0, $heap->allocate(60));
        $this->assertSame(0, $heap->allocate(PHP_INT_MAX));
    }

    public function testAFailedAllocationTakesNothing(): void
    {
        $heap = new BumpAllocator(4096, 4096 + 64);

        $heap->allocate(32);
        $before = $heap->remaining();

        $heap->allocate(1000);

        $this->assertSame($before, $heap->remaining());
        $this->assertNotSame(0, $heap->allocate(16));
    }

    public function testZeroBytesStillGivesAUniqueNonNullAddress(): void
    {
        $heap = new BumpAllocator(4096, 4096 + 64);

        $a = $heap->allocate(0);
        $b = $heap->allocate(0);

        $this->assertNotSame(0, $a);
        $this->assertNotSame($a, $b);
    }

    public function testFreeDoesNothing(): void
    {
        $heap = new BumpAllocator(4096, 4096 + 64);

        $a = $heap->allocate(16);
        $remaining = $heap->remaining();

        $heap->free($a);
        $heap->free(0);

        $this->assertSame($remaining, $heap->remaining());
    }

    public function testUsedAndRemainingAddUp(): void
    {
        $heap = new BumpAllocator(4096, 4096 + 1000);

        $heap->allocate(100);

        $this->assertSame(1000, $heap->used() + $heap->remaining());
        $this->assertGreaterThanOrEqual(100, $heap->used());
    }

    public function testTheRegionMustNotBeBackwardsOrIncludeNull(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new BumpAllocator(0, 100);
    }

    public function testAHugeOrNegativeRequestDoesNotOverflow(): void
    {
        $heap = new BumpAllocator(4096, 4096 + 64);

        $this->assertSame(0, $heap->allocate(-1));
        $this->assertSame(0, $heap->allocate(PHP_INT_MAX - 2, 8));
    }
}
