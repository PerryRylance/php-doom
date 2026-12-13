<?php

// What of i_system.c and m_misc.c can't be translated: the clock, and reading a whole file (a `struct stat`). The rest of i_system.c
// is translated. Hand-written. Analysed against the generated code (phpstan.built.neon).

namespace Doom;

final class Clock
{
    public static int $now = 0;

    /** whether time is what the wall clock says, at 35 tics a second (a viewer wants that), and not a counter */
    public static bool $realTime = false;

    /** @var int when the clock started, in nanoseconds */
    public static int $start = 0;
}

/**
 * The reference's clock, unless a viewer wants real time: one more every time it is asked, so the same game plays out the same way every run. Game state depends only
 * on the tic number (demo input is read by tic), so this decides only how tics fall between frames.
 */
function I_GetTime(): int
{
    if (Clock::$realTime)
    {
        if (Clock::$start === 0)
            Clock::$start = \hrtime(true);

        return intdiv((\hrtime(true) - Clock::$start) * 35, 1_000_000_000);
    }

    return ++Clock::$now;
}

/**
 * Reads a whole file into the zone, as m_misc.c's does: gives the address of its bytes in `*$buffer` and returns their number.
 */
function M_ReadFile(int $name, int $buffer): int
{
    $path = Machine::$memory->readCString($name);
    $bytes = \is_file($path) ? \file_get_contents($path) : false;

    if ($bytes === false)
        I_Error(Machine::cstring("Couldn't read file %s"), $name);

    $length = \strlen($bytes);
    $address = Z_Malloc($length, 1, 0);

    Machine::$memory->writeBytes($address, $bytes);
    Machine::$memory->write32($buffer, $address);

    return $length;
}
