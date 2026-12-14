<?php

namespace Doom;

/**
 * X keysyms to Doom's key codes (doomdef.h): the original's xlatekey in i_video.c, and as it did it: a key it has no code for goes
 * to the game as its keysym, which is more than the game looks at, so it does nothing.
 */
final class Keys
{
    // NB: X's keysyms (X11/keysymdef.h), for the keys the game has codes of its own for
    private const array MAP = [
        0xFF51 => 0xAC, // Left
        0xFF53 => 0xAE, // Right
        0xFF54 => 0xAF, // Down
        0xFF52 => 0xAD, // Up
        0xFF1B => 27,   // Escape
        0xFF0D => 13,   // Return
        0xFF09 => 9,    // Tab
        0xFFBE => 0x80 + 0x3B, // F1
        0xFFBF => 0x80 + 0x3C,
        0xFFC0 => 0x80 + 0x3D,
        0xFFC1 => 0x80 + 0x3E,
        0xFFC2 => 0x80 + 0x3F,
        0xFFC3 => 0x80 + 0x40,
        0xFFC4 => 0x80 + 0x41,
        0xFFC5 => 0x80 + 0x42,
        0xFFC6 => 0x80 + 0x43,
        0xFFC7 => 0x80 + 0x44, // F10
        0xFFC8 => 0x80 + 0x57, // F11
        0xFFC9 => 0x80 + 0x58, // F12
        0xFF08 => 127,  // BackSpace
        0xFFFF => 127,  // Delete
        0xFF13 => 0xFF, // Pause
        0xFFBD => 0x3D, // KP_Equal
        0x003D => 0x3D, // equal
        0xFFAD => 0x2D, // KP_Subtract
        0x002D => 0x2D, // minus
        0xFFE1 => 0x80 + 0x36, // Shift_L
        0xFFE2 => 0x80 + 0x36, // Shift_R
        0xFFE3 => 0x80 + 0x1D, // Control_L
        0xFFE4 => 0x80 + 0x1D, // Control_R
        0xFFE9 => 0x80 + 0x38, // Alt_L
        0xFFE7 => 0x80 + 0x38, // Meta_L
        0xFFEA => 0x80 + 0x38, // Alt_R
        0xFFE8 => 0x80 + 0x38  // Meta_R
    ];

    public static function fromKeysym(int $keysym): int
    {
        if (isset(self::MAP[$keysym]))
            return self::MAP[$keysym];

        // NB: A capital letter is its lower case
        if ($keysym >= 0x41 && $keysym <= 0x5A)
            return $keysym + 0x20;

        return $keysym;
    }
}
