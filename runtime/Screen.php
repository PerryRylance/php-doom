<?php

namespace Doom;

/**
 * Where what the game draws is shown (see X11). The game draws 320x200 pixels of palette indexes, and a screen is told the palette
 * and each finished frame.
 */
interface Screen
{
    /**
     * The palette as it is to be shown: 768 bytes, red, green and blue for each of 256 colours. Later frames are shown in it.
     */
    public function palette(string $palette): void;

    /**
     * A finished frame: one palette index per pixel, 320 x 200.
     */
    public function frame(string $pixels): void;

    /**
     * Called every time round the game's loop, for whatever the screen has to deal with (a window that has to be redrawn, or closed).
     *
     * @throws ScreenClosed if the screen is gone, which ends the game
     */
    public function poll(): void;
}
