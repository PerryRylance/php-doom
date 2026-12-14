<?php

namespace Tests\Unit\Runtime;

use Doom\ScreenClosed;
use Doom\X11;
use FFI;
use Tests\TestCase;

/**
 * The window, against a real X server: Xvfb, which is one that draws into memory instead of onto a screen, and it is all the rest
 * of the way (the connection, the window, XPutImage), with what is in the window read back out of the server.
 */
class X11Test extends TestCase
{
    /** @var resource|null */
    private $server = null;

    private string $display = '';
    private ?FFI $x = null;

    private static ?FFI $library = null;

    /** @var list<X11> */
    private array $screens = [];

    protected function setUp(): void
    {
        if (!extension_loaded('ffi') || trim((string) shell_exec('command -v Xvfb')) === '')
            $this->markTestSkipped('needs the FFI extension and Xvfb');

        // NB: -displayfd has the server choose a display that is free, and say which
        $process = proc_open(['Xvfb', '-displayfd', '3', '-screen', '0', '64x48x24'], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w'], 3 => ['pipe', 'w']], $pipes);

        $this->assertIsResource($process);
        $this->server = $process;

        stream_set_timeout($pipes[3], 10);

        $number = trim((string) fgets($pipes[3]));

        $this->assertNotSame('', $number, 'the X server did not start');

        $this->display = ":$number";
        // NB: As in X11: the library is not to be unloaded and loaded again
        $this->x = self::$library ??= FFI::cdef('
            typedef struct _XDisplay Display;
            typedef struct { int width, height; int xoffset; int format; char *data; int byte_order; int bitmap_unit; int bitmap_bit_order; int bitmap_pad; int depth; int bytes_per_line; int bits_per_pixel; } XImage;
            Display *XOpenDisplay(const char *name);
            int XCloseDisplay(Display *display);
            XImage *XGetImage(Display *display, unsigned long drawable, int x, int y, unsigned width, unsigned height, unsigned long plane_mask, int format);
            int XDestroyWindow(Display *display, unsigned long window);
            int XSync(Display *display, int discard);
            unsigned long XInternAtom(Display *display, const char *name, int only_if_exists);
            typedef union _XEvent
            {
                int type;
                struct
                {
                    int type;
                    unsigned long serial;
                    int send_event;
                    Display *display;
                    unsigned long window;
                    unsigned long message_type;
                    int format;
                    union { char b[20]; short s[10]; long l[5]; } data;
                } xclient;
                struct
                {
                    int type;
                    unsigned long serial;
                    int send_event;
                    Display *display;
                    unsigned long window;
                    unsigned long root;
                    unsigned long subwindow;
                    unsigned long time;
                    int x, y;
                    int x_root, y_root;
                    unsigned int state;
                    unsigned int keycode;
                    int same_screen;
                } xkey;
                long pad[24];
            } XEvent;
            unsigned char XKeysymToKeycode(Display *display, unsigned long keysym);
            int XSendEvent(Display *display, unsigned long window, int propagate, long event_mask, XEvent *event);', 'libX11.so.6');
    }

    /**
     * A window on the server, which is closed before the server is stopped (see X11::close()).
     */
    private function screen(int $width, int $height, int $scale): X11
    {
        return $this->screens[] = new X11($width, $height, $scale, $this->display);
    }

    protected function tearDown(): void
    {
        foreach ($this->screens as $screen)
            $screen->close();

        $this->screens = [];

        if ($this->server !== null)
        {
            proc_terminate($this->server);
            proc_close($this->server);
        }
    }

    /**
     * @return array<int, array<int, string>> the colour (red, green, blue) at each position, by row
     */
    private function pixels(int $window, int $width, int $height): array
    {
        $x = $this->x ?? $this->fail('no X');
        $display = $x->XOpenDisplay($this->display);
        $image = $x->XGetImage($display, $window, 0, 0, $width, $height, 0xFFFFFFFF, 2);
        $bytes = FFI::string($image->data, $width * $height * 4);
        $rows = [];

        for ($row = 0; $row < $height; $row++)
            for ($column = 0; $column < $width; $column++)
            {
                $at = ($row * $width + $column) * 4;
                $rows[$row][$column] = $bytes[$at + 2] . $bytes[$at + 1] . $bytes[$at];
            }

        $x->XCloseDisplay($display);

        return $rows;
    }

    public function testAFrameIsShownThroughThePaletteAndScaled(): void
    {
        $screen = $this->screen(4, 2, 3);

        $palette = str_repeat("\0", 768);
        $palette[1 * 3] = "\xC8";
        $palette[1 * 3 + 1] = "\x64";
        $palette[1 * 3 + 2] = "\x32";
        $palette[2 * 3] = "\x0A";
        $palette[2 * 3 + 1] = "\x0B";
        $palette[2 * 3 + 2] = "\x0C";

        $screen->palette($palette);

        // NB: Row 0 is index 1, 2, 1, 0 and row 1 is 0, 1, 2, 2
        $screen->frame("\x01\x02\x01\x00" . "\x00\x01\x02\x02");

        $a = "\xC8\x64\x32";
        $b = "\x0A\x0B\x0C";
        $black = "\0\0\0";

        $pixels = $this->pixels($screen->window(), 12, 6);

        // NB: Every source pixel is a 3x3 block
        foreach ([[0, $a], [1, $b], [2, $a], [3, $black]] as [$column, $colour])
            for ($dy = 0; $dy < 3; $dy++)
                for ($dx = 0; $dx < 3; $dx++)
                    $this->assertSame($colour, $pixels[$dy][$column * 3 + $dx], "row 0, column $column, offset $dx,$dy");

        foreach ([[0, $black], [1, $a], [2, $b], [3, $b]] as [$column, $colour])
            for ($dy = 0; $dy < 3; $dy++)
                for ($dx = 0; $dx < 3; $dx++)
                    $this->assertSame($colour, $pixels[3 + $dy][$column * 3 + $dx], "row 1, column $column, offset $dx,$dy");
    }

    public function testANewPaletteChangesTheFramesThatFollow(): void
    {
        $screen = $this->screen(2, 1, 1);

        $palette = str_repeat("\0", 768);
        $palette[5 * 3] = "\x11";

        $screen->palette($palette);
        $screen->frame("\x05\x05");

        $this->assertSame("\x11\0\0", $this->pixels($screen->window(), 2, 1)[0][0]);

        $palette[5 * 3] = "\x99";

        $screen->palette($palette);
        $screen->frame("\x05\x05");

        $this->assertSame("\x99\0\0", $this->pixels($screen->window(), 2, 1)[0][1]);
    }

    public function testTheGameEndsWhenTheWindowGoes(): void
    {
        $screen = $this->screen(4, 2, 1);
        $x = $this->x ?? $this->fail('no X');

        $screen->poll();

        $display = $x->XOpenDisplay($this->display);
        $x->XDestroyWindow($display, $screen->window());
        $x->XSync($display, 0);
        $x->XCloseDisplay($display);

        $this->expectException(ScreenClosed::class);

        // NB: The event is on its way, and polling for it is what the game does every time round
        for ($i = 0; $i < 200; $i++)
        {
            $screen->poll();
            usleep(5_000);
        }
    }

    /**
     * What a window manager sends when the window's close button is pressed: not the window going, but a message that the program
     * asked to be sent, which is how the game is closed in practice.
     */
    public function testTheGameEndsWhenTheWindowIsAskedToClose(): void
    {
        $screen = $this->screen(4, 2, 1);
        $x = $this->x ?? $this->fail('no X');

        $screen->poll();

        $display = $x->XOpenDisplay($this->display);
        $event = $x->new('XEvent');
        $event->xclient->type = 33;
        $event->xclient->window = $screen->window();
        $event->xclient->message_type = $x->XInternAtom($display, 'WM_PROTOCOLS', 0);
        $event->xclient->format = 32;
        $event->xclient->data->l[0] = $x->XInternAtom($display, 'WM_DELETE_WINDOW', 0);

        $x->XSendEvent($display, $screen->window(), 0, 0, FFI::addr($event));
        $x->XSync($display, 0);
        $x->XCloseDisplay($display);

        $this->expectExceptionMessage('The window was closed');

        for ($i = 0; $i < 200; $i++)
        {
            $screen->poll();
            usleep(5_000);
        }
    }

    public function testAMessageThatIsNotAskingToCloseDoesNotClose(): void
    {
        $screen = $this->screen(4, 2, 1);
        $x = $this->x ?? $this->fail('no X');

        $display = $x->XOpenDisplay($this->display);
        $event = $x->new('XEvent');
        $event->xclient->type = 33;
        $event->xclient->window = $screen->window();
        $event->xclient->message_type = $x->XInternAtom($display, 'WM_PROTOCOLS', 0);
        $event->xclient->format = 32;
        $event->xclient->data->l[0] = 12345;

        $x->XSendEvent($display, $screen->window(), 0, 0, FFI::addr($event));
        $x->XSync($display, 0);
        $x->XCloseDisplay($display);

        for ($i = 0; $i < 20; $i++)
        {
            $screen->poll();
            usleep(5_000);
        }

        $this->addToAssertionCount(1);
    }

    /**
     * Sends a key event to the window, as the X server would have: with the keycode the server has for the keysym, which is what the
     * game turns back into a keysym.
     */
    private function sendKey(X11 $screen, int $type, int $keysym): void
    {
        $x = $this->x ?? $this->fail('no X');
        $display = $x->XOpenDisplay($this->display);
        $event = $x->new('XEvent');
        $event->xkey->type = $type;
        $event->xkey->window = $screen->window();
        $event->xkey->keycode = $x->XKeysymToKeycode($display, $keysym);

        $this->assertNotSame(0, $event->xkey->keycode, "the server has no key for keysym $keysym");

        $x->XSendEvent($display, $screen->window(), 0, 0, FFI::addr($event));
        $x->XSync($display, 0);
        $x->XCloseDisplay($display);
    }

    /**
     * @return list<array{int, bool}> what the game was told
     */
    private function keys(X11 $screen, callable $act): array
    {
        $told = [];

        $screen->onKey(function (int $key, bool $down) use (&$told): void
        {
            $told []= [$key, $down];
        });

        $act();

        for ($i = 0; $i < 40; $i++)
        {
            $screen->poll();
            usleep(2_000);
        }

        return $told;
    }

    public function testAKeyGoesToTheGameAsItsDoomCodePressedThenReleased(): void
    {
        $screen = $this->screen(4, 2, 1);

        $told = $this->keys($screen, function () use ($screen): void
        {
            $this->sendKey($screen, 2, 0xFF51);
            $this->sendKey($screen, 3, 0xFF51);
            $this->sendKey($screen, 2, 0x61);
            $this->sendKey($screen, 2, 0xFFE3);
        });

        $this->assertSame([[0xAC, true], [0xAC, false], [0x61, true], [0x80 + 0x1D, true]], $told);
    }

    public function testKeysStillDownWhenTheWindowLosesTheKeyboardAreLetGo(): void
    {
        $screen = $this->screen(4, 2, 1);

        $told = $this->keys($screen, function () use ($screen): void
        {
            $this->sendKey($screen, 2, 0xFF52);
            $this->sendKey($screen, 2, 0xFFE1);
            $this->sendKey($screen, 3, 0xFF52);
            $this->sendKey($screen, 10, 0x61);
        });

        // NB: Up was let go of, so only shift is left down when the focus goes, and it is let go of for it
        $this->assertSame([[0xAD, true], [0x80 + 0x36, true], [0xAD, false], [0x80 + 0x36, false]], $told);
    }

    public function testWithNoDisplayItSaysSo(): void
    {
        putenv('DISPLAY');

        $this->expectExceptionMessageMatches('/DISPLAY is not set/');

        new X11(4, 2, 1);
    }

    public function testADisplayThatIsNotThereIsSaidSoToo(): void
    {
        $this->expectExceptionMessageMatches("/Can't open the X display/");

        new X11(4, 2, 1, '127.0.0.1:59');
    }
}
