<?php

namespace Tests\Unit\Runtime;

use Doom\Keys;
use Tests\TestCase;

/**
 * X keysyms (X11/keysymdef.h) to Doom's key codes (doomdef.h), as the original's xlatekey did.
 */
class KeysTest extends TestCase
{
    /**
     * @return array<string, array{int, int}>
     */
    public static function keys(): array
    {
        return [
            'left' => [0xFF51, 0xAC],
            'right' => [0xFF53, 0xAE],
            'up' => [0xFF52, 0xAD],
            'down' => [0xFF54, 0xAF],
            'escape' => [0xFF1B, 27],
            'return' => [0xFF0D, 13],
            'tab' => [0xFF09, 9],
            'f1' => [0xFFBE, 0x80 + 0x3B],
            'f10' => [0xFFC7, 0x80 + 0x44],
            'f11' => [0xFFC8, 0x80 + 0x57],
            'f12' => [0xFFC9, 0x80 + 0x58],
            'backspace' => [0xFF08, 127],
            'delete is backspace' => [0xFFFF, 127],
            'pause' => [0xFF13, 0xFF],
            'equal' => [0x3D, 0x3D],
            'keypad equal' => [0xFFBD, 0x3D],
            'minus' => [0x2D, 0x2D],
            'keypad minus' => [0xFFAD, 0x2D],
            'left shift' => [0xFFE1, 0x80 + 0x36],
            'right shift' => [0xFFE2, 0x80 + 0x36],
            'left control' => [0xFFE3, 0x80 + 0x1D],
            'right control' => [0xFFE4, 0x80 + 0x1D],
            'left alt' => [0xFFE9, 0x80 + 0x38],
            'right alt' => [0xFFEA, 0x80 + 0x38],
            'left meta' => [0xFFE7, 0x80 + 0x38],
            'right meta' => [0xFFE8, 0x80 + 0x38],
            'space' => [0x20, 0x20],
            'a' => [0x61, 0x61],
            'a with shift is a' => [0x41, 0x61],
            'z with shift is z' => [0x5A, 0x7A],
            'zero' => [0x30, 0x30],
            'tilde' => [0x7E, 0x7E],
            'a key with no code goes through as it is' => [0xFF55, 0xFF55]
        ];
    }

    /**
     * @dataProvider keys
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('keys')]
    public function testItIsWhatTheOriginalMadeOfIt(int $keysym, int $expected): void
    {
        $this->assertSame($expected, Keys::fromKeysym($keysym));
    }
}
