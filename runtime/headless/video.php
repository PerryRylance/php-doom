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

    private const int EV_KEYDOWN = 0;
    private const int EV_KEYUP = 1;

    /** the game's `event_t` for the keys posted, in emulated memory (D_PostEvent copies it, so it is reused) */
    private static int $event = 0;

    /** the number of calls of I_StartTic so far, which is what a scripted input is timed by */
    private static int $calls = 0;

    /** @var list<array{int, bool, int}>|null call, down, key: what PHPDOOM_INPUT says to post (see reference/i_video.c) */
    private static ?array $script = null;

    /**
     * A key goes to the game: a Doom key code (see doomdef.h), pressed or released.
     */
    public static function postKey(int $key, bool $down): void
    {
        if (self::$event === 0)
            self::$event = malloc(16);

        Machine::$memory->write32(self::$event, $down ? self::EV_KEYDOWN : self::EV_KEYUP);
        Machine::$memory->write32(self::$event + 4, $key);
        Machine::$memory->write32(self::$event + 8, 0);
        Machine::$memory->write32(self::$event + 12, 0);

        D_PostEvent(self::$event);
    }

    /**
     * Keys as if typed, for tests: the file named by PHPDOOM_INPUT, lines `call down|up key`, where `call` is the number of the call
     * of I_StartTic that posts the event (the first is 1) and `key` is a Doom key code (decimal or 0x..) or a single character. The
     * reference does the same with the same file, and the traces are compared.
     */
    public static function scripted(): void
    {
        if (self::$script === null)
        {
            self::$script = [];

            $path = \getenv('PHPDOOM_INPUT');

            if (\is_string($path) && $path !== '')
            {
                $lines = \file($path, FILE_IGNORE_NEW_LINES);

                if ($lines === false)
                    throw new \RuntimeException("Couldn't read the input $path");

                foreach ($lines as $line)
                    if ($line !== '' && $line[0] !== '#' && \preg_match('/^\s*(\d+)\s+(\S+)\s+(\S+)/', $line, $m) === 1)
                        self::$script []= [(int) $m[1], $m[2] !== 'up', \strlen($m[3]) === 1 && !\ctype_digit($m[3]) ? \ord($m[3]) : (int) \intval($m[3], 0)];
            }
        }

        self::$calls++;

        foreach (self::$script as [$call, $down, $key])
            if ($call === self::$calls)
                self::postKey($key, $down);
    }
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
    Video::scripted();
    Video::$screen?->poll();
}
