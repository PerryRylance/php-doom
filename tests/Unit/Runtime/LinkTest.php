<?php

namespace Tests\Unit\Runtime;

use Doom\Link;
use Doom\ViewerGone;
use Tests\TestCase;

class LinkTest extends TestCase
{
    private Link $link;

    /** @var resource */
    private $viewer;

    protected function setUp(): void
    {
        $this->link = new Link(4, 2);
        $this->link->listen('127.0.0.1', 0);

        // NB: The connection waits in the listening socket's queue until the game asks for it, so this and wait() can be in one process
        $this->viewer = stream_socket_client('tcp://127.0.0.1:' . $this->link->port(), $code, $message, 2) ?: $this->fail("No connection: $message");
        $this->link->wait();
    }

    protected function tearDown(): void
    {
        $this->link->close();
    }

    /**
     * @return list<array{string, string}>
     */
    private function messages(int $count): array
    {
        stream_set_timeout($this->viewer, 2);

        $messages = [];

        for ($i = 0; $i < $count; $i++)
        {
            $header = fread($this->viewer, 5);

            if ($header === false || strlen($header) < 5)
                break;

            $unpacked = unpack('V', substr($header, 1));
            $length = is_array($unpacked) && is_int($unpacked[1] ?? null) ? $unpacked[1] : 0;
            $payload = '';

            while (strlen($payload) < $length)
            {
                $chunk = fread($this->viewer, max(1, $length - strlen($payload)));

                if ($chunk === false || $chunk === '')
                    break;

                $payload .= $chunk;
            }

            $messages []= [$header[0], $payload];
        }

        return $messages;
    }

    public function testTheViewerIsToldTheSizeThenGivenPalettesAndFramesInOrder(): void
    {
        $palette = str_repeat("\x10\x20\x30", 256);

        $this->link->palette($palette);
        $this->link->frame("\x00\x01\x02\x03\x04\x05\x06\x07");
        $this->link->frame("\x07\x06\x05\x04\x03\x02\x01\x00");

        $this->assertSame([
            ['H', pack('vv', 4, 2)],
            ['P', $palette],
            ['F', "\x00\x01\x02\x03\x04\x05\x06\x07"],
            ['F', "\x07\x06\x05\x04\x03\x02\x01\x00"]
        ], $this->messages(4));
    }

    public function testAPaletteIsSentWhenItChangesAndNotWhenItDoesNot(): void
    {
        $this->link->palette(str_repeat("\x05", 768));
        $this->link->palette(str_repeat("\x05", 768));
        $this->link->palette(str_repeat("\x06", 768));

        $this->assertSame(['H', 'P', 'P'], array_column($this->messages(3), 0));
        $this->assertSame([], $this->messages(1), 'nothing more was sent');
    }

    public function testAFrameLargerThanTheSocketBuffersIsSentWhole(): void
    {
        $frame = random_bytes(64000);

        // NB: More than a socket takes in one go: the writes go on as the viewer reads, which here is a child process
        $pid = pcntl_fork();

        if ($pid === 0)
        {
            usleep(100_000);
            $this->link->frame($frame);
            exit(0);
        }

        $this->assertSame([['H', pack('vv', 4, 2)], ['F', $frame]], $this->messages(2));

        pcntl_waitpid($pid, $status);
    }

    public function testTheGameStopsWhenTheViewerGoes(): void
    {
        fclose($this->viewer);

        $this->expectException(ViewerGone::class);

        // NB: The first write after a close may be taken by the socket layer, the next is refused
        for ($i = 0; $i < 100; $i++)
        {
            $this->link->frame(str_repeat("\x00", 64000));
            usleep(1000);
        }
    }
}
