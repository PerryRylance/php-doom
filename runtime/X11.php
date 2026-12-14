<?php

// A window on an X display, through libX11 by FFI: the real video of the game. Hand-written, and not part of the translation.
//
// The game is an X client and `DISPLAY` is wherever the picture should be: an X server on this machine or, for a game in a container,
// the host's (a TCP socket, or the unix socket mounted in). Nothing is sent to anything but X: a frame is one XPutImage.
//
// A frame is looked up through the palette on the way (one strtr over a table of 256 four-byte pixels, about a millisecond, not a loop
// over the pixels) and made `scale` times as big in each direction, since 320x200 is small on a modern screen: by strtr again for
// the width, and repeating each row for the height.

namespace Doom;

use FFI;

final class X11 implements Screen
{
    private const int KEY_PRESS = 2;
    private const int KEY_RELEASE = 3;
    private const int FOCUS_OUT = 10;
    private const int EXPOSE = 12;
    private const int CLIENT_MESSAGE = 33;
    private const int DESTROY_NOTIFY = 17;

    private const int KEY_PRESS_MASK = 1 << 0;
    private const int KEY_RELEASE_MASK = 1 << 1;
    private const int FOCUS_CHANGE_MASK = 1 << 21;
    private const int EXPOSURE_MASK = 1 << 15;
    private const int STRUCTURE_NOTIFY_MASK = 1 << 17;

    private const int ZPIXMAP = 2;

    /** a size hint's flags: the smallest and the largest size are given, which are the same, so the window can't be resized */
    private const int P_MIN_SIZE = 1 << 4;
    private const int P_MAX_SIZE = 1 << 5;

    private static ?FFI $library = null;

    private FFI $x;

    private FFI\CData $display;
    private int $window;
    private FFI\CData $gc;
    private FFI\CData $image;
    private FFI\CData $buffer;
    private FFI\CData $event;
    private int $deleteAtom;

    private int $pixelWidth;
    private int $pixelHeight;

    /** @var array<string, string> the pixel of each palette index, repeated `scale` times, for a row */
    private array $pixels = [];

    /** @var array<int, int> bits to shift each of red, green, blue into a pixel */
    private array $shifts;

    private string $last = '';

    private bool $open = true;

    /** @var (\Closure(int, bool): void)|null told of each key, as its Doom code and whether it is down */
    private ?\Closure $onKey = null;

    /** @var array<int, true> the keys that are down, by Doom code */
    private array $held = [];

    public function __construct(private int $width, private int $height, private int $scale = 2, ?string $display = null, string $title = 'PHP DOOM')
    {
        if (!extension_loaded('ffi'))
            throw new \RuntimeException("PHP's FFI extension isn't loaded");

        // NB: Kept for the life of the process: letting go of the library unloads it, and Xlib doesn't survive being loaded a second time
        $this->x = self::$library ??= FFI::cdef(self::DECLARATIONS, 'libX11.so.6');

        $name = $display ?? (\getenv('DISPLAY') ?: '');

        if ($name === '')
            throw new \RuntimeException('No X display: DISPLAY is not set. Give the container the display of your X server (see docs/PLAYING.md).');

        $opened = $this->x->XOpenDisplay($name);

        if ($opened === null)
            throw new \RuntimeException("Can't open the X display $name. Is the X server running, and does it accept connections from here?");

        $this->display = $opened;

        $screen = $this->x->XDefaultScreen($this->display);
        $visual = $this->x->XDefaultVisual($this->display, $screen);
        $depth = $this->x->XDefaultDepth($this->display, $screen);

        if (($depth !== 24 && $depth !== 32) || $visual->class !== 4)
            throw new \RuntimeException("The X display is not 24 or 32 bit true colour (depth $depth), which is all that is supported");

        // NB: Where red, green and blue go in a pixel is whatever the display says
        $this->shifts = [self::shift((int) $visual->red_mask), self::shift((int) $visual->green_mask), self::shift((int) $visual->blue_mask)];

        $this->pixelWidth = $width * $scale;
        $this->pixelHeight = $height * $scale;

        $root = $this->x->XRootWindow($this->display, $screen);
        $this->window = (int) $this->x->XCreateSimpleWindow($this->display, $root, 0, 0, $this->pixelWidth, $this->pixelHeight, 0, 0, 0);

        $this->x->XStoreName($this->display, $this->window, $title);
        $this->x->XSelectInput($this->display, $this->window, self::KEY_PRESS_MASK | self::KEY_RELEASE_MASK | self::FOCUS_CHANGE_MASK | self::EXPOSURE_MASK | self::STRUCTURE_NOTIFY_MASK);

        // NB: By default a key that is held down arrives as a release and a press for every repeat, with this as a press for every
        // repeat and the release when it is let go: which is what the game wants of a key that is held. A server without it says no, and
        // the game copes with the other, as it always did
        $this->x->XkbSetDetectableAutoRepeat($this->display, 1, null);

        // NB: Closing the window arrives as a message to the program, if the program asks for it, and not as the connection being cut
        $this->deleteAtom = (int) $this->x->XInternAtom($this->display, 'WM_DELETE_WINDOW', 0);
        $atoms = $this->x->new('unsigned long[1]');
        $atoms[0] = $this->deleteAtom;
        $this->x->XSetWMProtocols($this->display, $this->window, $atoms, 1);

        $hints = $this->x->new('XSizeHints');
        $hints->flags = self::P_MIN_SIZE | self::P_MAX_SIZE;
        $hints->min_width = $hints->max_width = $this->pixelWidth;
        $hints->min_height = $hints->max_height = $this->pixelHeight;
        $this->x->XSetWMNormalHints($this->display, $this->window, FFI::addr($hints));

        $this->gc = $this->x->XCreateGC($this->display, $this->window, 0, null);
        $this->buffer = $this->x->new('char[' . ($this->pixelWidth * $this->pixelHeight * 4) . ']');
        $this->image = $this->x->XCreateImage($this->display, $visual, $depth, self::ZPIXMAP, 0, $this->buffer, $this->pixelWidth, $this->pixelHeight, 32, 0)
            ?? throw new \RuntimeException("Couldn't make an image for the window");

        if ($this->image->bits_per_pixel !== 32 || $this->image->byte_order !== 0)
            throw new \RuntimeException('The X display wants pixels that are not 32 bits, least significant byte first, which is all that is supported');

        $this->event = $this->x->new('XEvent');

        $this->palette(str_repeat("\0", 768));
        $this->x->XMapWindow($this->display, $this->window);
        $this->x->XSync($this->display, 0);
    }

    public function __destruct()
    {
        $this->close();
    }

    /**
     * Closes the connection to the display (and with it the window). Does nothing if it is already closed, and must be done while
     * the server is still there: Xlib treats a connection that has been cut under it as a fatal error and ends the process.
     */
    public function close(): void
    {
        if ($this->open)
        {
            $this->open = false;

            $this->x->XCloseDisplay($this->display);
        }
    }

    /**
     * The id of the window (for tests, which look at what is in it).
     */
    public function window(): int
    {
        return $this->window;
    }

    /**
     * Who is told of the keys: `$onKey($doomKey, $down)`, with the key as the game's code for it (see Keys).
     *
     * @param \Closure(int, bool): void $onKey
     */
    public function onKey(\Closure $onKey): void
    {
        $this->onKey = $onKey;
    }

    public function palette(string $palette): void
    {
        $this->pixels = [];

        for ($i = 0; $i < 256; $i++)
        {
            $value = (ord($palette[$i * 3]) << $this->shifts[0]) | (ord($palette[$i * 3 + 1]) << $this->shifts[1]) | (ord($palette[$i * 3 + 2]) << $this->shifts[2]);

            $this->pixels[chr($i)] = str_repeat(pack('V', $value), $this->scale);
        }
    }

    public function frame(string $pixels): void
    {
        $this->last = $pixels;

        $this->draw();
    }

    public function poll(): void
    {
        while ($this->x->XPending($this->display) > 0)
        {
            $this->x->XNextEvent($this->display, FFI::addr($this->event));

            $type = $this->event->type;

            if ($type === self::KEY_PRESS || $type === self::KEY_RELEASE)
                $this->key(Keys::fromKeysym((int) $this->x->XLookupKeysym(FFI::addr($this->event->xkey), 0)), $type === self::KEY_PRESS);
            else if ($type === self::FOCUS_OUT)
            {
                // NB: A key let go of while another window has the keyboard isn't heard of here, and would stay down
                foreach (array_keys($this->held) as $key)
                    $this->key($key, false);
            }
            else if ($type === self::EXPOSE)
            {
                // NB: What was in a window that has been covered is gone, so it is drawn again
                if ($this->last !== '')
                    $this->draw();
            }
            else if ($type === self::CLIENT_MESSAGE && $this->event->xclient->data->l[0] === $this->deleteAtom)
                throw new ScreenClosed('The window was closed');
            else if ($type === self::DESTROY_NOTIFY)
                throw new ScreenClosed('The window was destroyed');
        }
    }

    private function key(int $key, bool $down): void
    {
        if ($down)
            $this->held[$key] = true;
        else
            unset($this->held[$key]);

        if ($this->onKey !== null)
            ($this->onKey)($key, $down);
    }

    private function draw(): void
    {
        $wide = strtr($this->last, $this->pixels);
        $rowBytes = $this->width * $this->scale * 4;

        if ($this->scale === 1)
            $bytes = $wide;
        else
        {
            $rows = [];

            for ($y = 0; $y < $this->height; $y++)
                $rows []= str_repeat(substr($wide, $y * $rowBytes, $rowBytes), $this->scale);

            $bytes = implode('', $rows);
        }

        FFI::memcpy($this->buffer, $bytes, \strlen($bytes));

        $this->x->XPutImage($this->display, $this->window, $this->gc, $this->image, 0, 0, 0, 0, $this->pixelWidth, $this->pixelHeight);

        // NB: Waiting for the server to have it keeps the game from running ahead of a display that is slow (a remote one, say)
        $this->x->XSync($this->display, 0);
    }

    private static function shift(int $mask): int
    {
        return $mask === 0 ? 0 : (int) log($mask & -$mask, 2);
    }

    private const string DECLARATIONS = <<<'C'
        typedef struct _XDisplay Display;
        typedef unsigned long XID;

        typedef struct
        {
            void *ext_data;
            unsigned long visualid;
            int class;
            unsigned long red_mask, green_mask, blue_mask;
            int bits_per_rgb;
            int map_entries;
        } Visual;

        typedef struct _XImage
        {
            int width, height;
            int xoffset;
            int format;
            char *data;
            int byte_order;
            int bitmap_unit;
            int bitmap_bit_order;
            int bitmap_pad;
            int depth;
            int bytes_per_line;
            int bits_per_pixel;
            unsigned long red_mask, green_mask, blue_mask;
        } XImage;

        typedef struct
        {
            long flags;
            int x, y;
            int width, height;
            int min_width, min_height;
            int max_width, max_height;
            int width_inc, height_inc;
            struct { int x, y; } min_aspect, max_aspect;
            int base_width, base_height;
            int win_gravity;
        } XSizeHints;

        typedef union _XEvent
        {
            int type;
            struct
            {
                int type;
                unsigned long serial;
                int send_event;
                Display *display;
                XID window;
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
                XID window;
                XID root;
                XID subwindow;
                unsigned long time;
                int x, y;
                int x_root, y_root;
                unsigned int state;
                unsigned int keycode;
                int same_screen;
            } xkey;
            long pad[24];
        } XEvent;

        Display *XOpenDisplay(const char *name);
        int XCloseDisplay(Display *display);
        int XDefaultScreen(Display *display);
        XID XRootWindow(Display *display, int screen);
        Visual *XDefaultVisual(Display *display, int screen);
        int XDefaultDepth(Display *display, int screen);
        XID XCreateSimpleWindow(Display *display, XID parent, int x, int y, unsigned int width, unsigned int height, unsigned int border_width, unsigned long border, unsigned long background);
        int XStoreName(Display *display, XID window, const char *name);
        int XSelectInput(Display *display, XID window, long mask);
        unsigned long XInternAtom(Display *display, const char *name, int only_if_exists);
        int XSetWMProtocols(Display *display, XID window, unsigned long *protocols, int count);
        void XSetWMNormalHints(Display *display, XID window, XSizeHints *hints);
        void *XCreateGC(Display *display, XID drawable, unsigned long mask, void *values);
        XImage *XCreateImage(Display *display, Visual *visual, unsigned int depth, int format, int offset, char *data, unsigned int width, unsigned int height, int bitmap_pad, int bytes_per_line);
        int XPutImage(Display *display, XID drawable, void *gc, XImage *image, int src_x, int src_y, int dest_x, int dest_y, unsigned int width, unsigned int height);
        int XMapWindow(Display *display, XID window);
        int XSync(Display *display, int discard);
        int XPending(Display *display);
        int XNextEvent(Display *display, XEvent *event);
        unsigned long XLookupKeysym(void *key_event, int index);
        int XkbSetDetectableAutoRepeat(Display *display, int detectable, int *supported);
        C;
}
