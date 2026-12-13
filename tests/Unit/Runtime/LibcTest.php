<?php

namespace Tests\Unit\Runtime;

use Doom\Machine;
use Doom\Stack;
use PerryRylance\PhpDoom\Memory\Layout;
use Tests\TestCase;

use function Doom\malloc;

class LibcTest extends TestCase
{
    private int $sp;

    protected function setUp(): void
    {
        // NB: The machine is global and so is the stack pointer, which tests of translated code check: this puts it back
        $this->sp = Stack::$sp;

        Machine::boot(new Layout(4096, 4096, 65536));
    }

    protected function tearDown(): void
    {
        Stack::$sp = $this->sp;
    }

    /**
     * Doom's IdentifyVersion allocates `strlen(dir) + 1 + 8 + 1` and then writes "dir/doomu.wad" and its terminator, which is
     * `strlen(dir) + 11` bytes: one past the end. A real malloc has room after a block and it does no harm; here it used to
     * overwrite the start of the next block whenever the length fell on a boundary (a game that wouldn't find its WAD, depending on
     * the process id in a directory name).
     */
    public function testAOneByteOverrunDoesNotDamageTheNextBlockAtAnyLength(): void
    {
        for ($length = 1; $length <= 40; $length++)
        {
            $block = malloc($length + 1 + 8 + 1);
            $next = malloc(16);

            Machine::$memory->writeBytes($next, str_repeat("\xAA", 16));
            Machine::$memory->writeBytes($block, str_repeat('x', $length + 10) . "\0");

            $this->assertSame(str_repeat("\xAA", 16), Machine::$memory->readBytes($next, 16), "a directory name of $length characters");
        }
    }
}
