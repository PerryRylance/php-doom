<?php

// The video link: where the game sends what it draws, for a viewer to show. Hand-written, and not part of the translation.
//
// One viewer, on this machine, and the game waits for it to connect before it starts. Everything is synchronous: a write goes when
// the viewer can take it, so a viewer that doesn't read holds the game up, and one that goes away stops it.
//
// Raw, uncompressed messages, each `type (1 byte), length (4 bytes, little endian), payload`:
//
//   H  4 bytes   sent once on connecting: width and height (two 16-bit little endian numbers)
//   P  768 bytes the palette as it is to be shown (R, G, B for each of 256 colours, already through the gamma table), sent each
//                time it changes, and always before the frame it is for
//   F  w*h bytes a frame: one palette index per pixel, row by row, sent for every frame the game finishes

namespace Doom;

final class Link
{
    /** @var resource|null */
    private $server = null;

    /** @var resource|null */
    private $viewer = null;

    private string $palette = '';

    public function __construct(private int $width, private int $height) {}

    /**
     * Starts listening. Port 0 is any free port, which is for tests; `port()` says which.
     */
    public function listen(string $address, int $port): void
    {
        $server = @stream_socket_server("tcp://$address:$port", $code, $message);

        if ($server === false)
            throw new \RuntimeException("Can't listen on $address:$port: $message ($code)");

        $this->server = $server;
    }

    public function port(): int
    {
        $name = $this->server === null ? false : stream_socket_get_name($this->server, false);

        return $name === false ? 0 : (int) substr($name, (int) strrpos($name, ':') + 1);
    }

    /**
     * Waits for the viewer, and tells it the size of the screen.
     */
    public function wait(): void
    {
        $server = $this->server ?? throw new \LogicException('Not listening');
        $viewer = @stream_socket_accept($server, -1);

        if ($viewer === false)
            throw new \RuntimeException("No viewer connected");

        $this->viewer = $viewer;

        $this->send('H', pack('vv', $this->width, $this->height));
    }

    /**
     * The palette changes (nothing is sent if it hasn't).
     */
    public function palette(string $palette): void
    {
        if ($palette !== $this->palette)
        {
            $this->palette = $palette;

            $this->send('P', $palette);
        }
    }

    /**
     * A finished frame, `width * height` palette indexes.
     */
    public function frame(string $pixels): void
    {
        $this->send('F', $pixels);
    }

    public function close(): void
    {
        if ($this->viewer !== null)
            \fclose($this->viewer);

        if ($this->server !== null)
            \fclose($this->server);

        $this->viewer = $this->server = null;
    }

    private function send(string $type, string $payload): void
    {
        $viewer = $this->viewer ?? throw new \LogicException('No viewer is connected');
        $bytes = $type . pack('V', \strlen($payload)) . $payload;

        for ($sent = 0, $total = \strlen($bytes); $sent < $total; $sent += $written)
        {
            $written = @\fwrite($viewer, $sent === 0 ? $bytes : (string) substr($bytes, $sent));

            // NB: The viewer has gone, so there is no one to play to
            if ($written === false || $written === 0)
                throw new ViewerGone('The viewer disconnected');
        }
    }
}
