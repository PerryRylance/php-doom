<?php

namespace Doom;

/**
 * The function table: what a function pointer indexes (index 0 is NULL, and 1 is the first function by name, as the data stage
 * numbered them). Filled by the generated build/php/Functions.php, which is loaded after the translated files.
 */
final class Funcs
{
    /** @var array<int, \Closure> */
    public static array $table = [];

    /** @var array<string, int> a function's name in C => its index in the table */
    public static array $index = [];

    /** @var array<string, true> the PHP names of functions that are private to their file */
    public static array $static = [];
}
