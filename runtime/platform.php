<?php

// The platform layer's functions the translated game calls (docs/WORKING-PLAN.md, step 25). Hand-written.
//
// For now only what the translated code so far needs, as stubs that stop with a message, so the generated PHP has
// something to call and to be analysed against.

namespace Doom;

use RuntimeException;

/**
 * Doom's I_Error: prints the message and exits. The first argument is a C string in emulated memory, and the rest are
 * its printf arguments.
 */
function I_Error(int $error, int|float ...$arguments): never
{
    throw new RuntimeException('I_Error: ' . format($error, array_values($arguments)));
}

/**
 * Debug dumps that write to a FILE, which the platform layer would provide. Nothing in the game calls them.
 */
function Z_FileDumpHeap(int $file): void
{
    throw new RuntimeException('Z_FileDumpHeap is not provided');
}

function W_Profile(): void
{
    throw new RuntimeException('W_Profile is not provided');
}

/**
 * Doom's I_ZoneBase: the memory for the zone, which is one malloc of 6 MB (the default of the original's -mb option), and
 * its size written to `*$size`.
 */
function I_ZoneBase(int $size): int
{
    $bytes = \PerryRylance\PhpDoom\Memory\Layout::ZONE;

    Machine::$memory->write32($size, $bytes);

    return malloc($bytes);
}
