<?php

namespace Doom;

use PerryRylance\PhpDoom\Memory\BumpAllocator;
use PerryRylance\PhpDoom\Memory\Layout;
use PerryRylance\PhpDoom\Memory\Memory;

/**
 * The emulated machine the translated code runs on: its memory, its heap (what malloc gives), and the files it has open.
 * Set up once by `boot`, then the libc functions in libc.php and the platform layer work on it.
 */
final class Machine
{
    public static Memory $memory;

    public static BumpAllocator $heap;

    /** @var array<int, resource> file descriptor => stream */
    public static array $files = [];

    /** @var array<int, resource> FILE pointer => stream, for what fopen opened */
    public static array $streams = [];

    /** @var array<int, int> allocation address => its size, for realloc */
    public static array $sizes = [];

    /** what was printed, when it isn't going to the terminal */
    public static string $output = '';

    public static bool $echo = true;

    /** @var array<string, int> C strings made for the platform layer: text => address */
    private static array $strings = [];

    /**
     * A constant C string in emulated memory (for passing to the game's functions), made once.
     */
    public static function cstring(string $text): int
    {
        if (!isset(self::$strings[$text]))
        {
            $address = malloc(\strlen($text) + 1);

            self::$memory->writeBytes($address, $text . "\0");
            self::$strings[$text] = $address;
        }

        return self::$strings[$text];
    }

    /**
     * @param string $image the initial data segment, written at the start of the data region
     */
    public static function boot(Layout $layout, string $image = '', ?Memory $memory = null): void
    {
        self::$memory = $memory ?? new Memory($layout->size);
        self::$heap = new BumpAllocator($layout->heapStart, $layout->heapEnd);
        self::$files = [];
        self::$streams = [];
        self::$sizes = [];
        self::$output = '';
        self::$strings = [];

        if ($image !== '')
            self::$memory->writeBytes($layout->dataStart, $image);

        Stack::$sp = $layout->stackTop;
    }
}
