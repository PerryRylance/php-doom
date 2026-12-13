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
    throw new RuntimeException("I_Error: the message is at address $error in emulated memory" . ($arguments === [] ? '' : ' (with ' . count($arguments) . ' arguments)'));
}
