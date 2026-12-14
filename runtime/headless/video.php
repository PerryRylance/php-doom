<?php

// Headless replacement for i_video.c: the same as reference/i_video.c. There is no window: screens[0] is an ordinary buffer in
// emulated memory, and each finished frame is hashed (the indexed pixels, then the gamma-corrected palette that would be
// shown) and written to the trace. Showing it in a window is a platform layer of its own, which provides these same functions.
//
// Hand-written. Analysed against the generated code (phpstan.built.neon).

namespace Doom;

const SCREENWIDTH = 320;
const SCREENHEIGHT = 200;

final class Video
{
    /** the palette as it would be shown: 768 bytes, through the gamma table */
    public static string $shown = '';

    /** where finished frames and palettes go to be shown (see X11), if anywhere */
    public static ?Screen $screen = null;
}

function I_InitGraphics(): void
{
    $GLOBALS[G::SCREENS][0] = malloc(SCREENWIDTH * SCREENHEIGHT);
}

function I_ShutdownGraphics(): void
{
}

function I_SetPalette(int $palette): void
{
    $gamma = $GLOBALS[G::GAMMATABLE][Machine::$memory->read32s(A::USEGAMMA)];
    $shown = '';

    // NB: As UploadNewPalette does: through the gamma table, which is what X would be given
    foreach (\array_values(\unpack('C*', Machine::$memory->readBytes($palette, 768)) ?: []) as $value)
        $shown .= \chr((is_int($value) ? $gamma[$value] : 0) & 255);

    Video::$shown = $shown;
    Video::$screen?->palette($shown);
}

function I_UpdateNoBlit(): void
{
}

function I_FinishUpdate(): void
{
    if (Trace::active() || Video::$screen !== null)
    {
        $pixels = Machine::$memory->readBytes($GLOBALS[G::SCREENS][0], SCREENWIDTH * SCREENHEIGHT);

        if (Trace::active())
            Trace::frame($pixels, Video::$shown);

        Video::$screen?->frame($pixels);
    }
}

function I_ReadScreen(int $scr): void
{
    Machine::$memory->memcpy($scr, $GLOBALS[G::SCREENS][0], SCREENWIDTH * SCREENHEIGHT);
}

function I_StartFrame(): void
{
}

function I_StartTic(): void
{
    Video::$screen?->poll();
}
