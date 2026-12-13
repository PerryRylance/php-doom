<?php

// The C library functions the translated code calls, as the machine does them. PHP resolves an unqualified call from
// namespace Doom to a function here before a global one, so `abs(x)` in translated code is this and not PHP's.
//
// Hand-written. Tested against the compiler's own results.

namespace Doom;

/**
 * C's abs on a 32-bit int: abs(INT_MIN) is INT_MIN (PHP's would be 2147483648).
 */
function abs(int $x): int
{
    return $x < 0 ? (-$x << 32) >> 32 : $x;
}
