<?php

namespace Doom;

/**
 * The emulated stack: where a function that has locals with addresses puts them. The stack grows down, and `$sp` is the
 * lowest address in use. A function takes its frame from it on entry and gives it back on every return.
 */
final class Stack
{
    public static int $sp = 0;
}
