<?php

// The C library functions the translated code calls, as the machine does them. PHP resolves an unqualified call from
// namespace Doom to a function here before a global one, so `abs(x)` in translated code is this and not PHP's.
//
// Pointers are addresses in the emulated memory (Machine::$memory). Hand-written. Tested against the compiler's own results.

namespace Doom;

use RuntimeException;

/**
 * C's abs on a 32-bit int: abs(INT_MIN) is INT_MIN (PHP's would be 2147483648).
 */
function abs(int $x): int
{
    return $x < 0 ? (-$x << 32) >> 32 : $x;
}

function strlen(int $s): int
{
    return Machine::$memory->strlen($s);
}

function strcpy(int $to, int $from): int
{
    Machine::$memory->writeBytes($to, Machine::$memory->readCString($from) . "\0");

    return $to;
}

/**
 * A C string of at most $n bytes: up to the first NUL, or $n bytes if there isn't one.
 */
function bounded(int $address, int $n): string
{
    if ($n <= 0)
        return '';

    $bytes = Machine::$memory->readBytes($address, $n);
    $end = strpos($bytes, "\0");

    return $end === false ? $bytes : substr($bytes, 0, $end);
}

/**
 * Copies at most $n bytes, and pads with zeros up to $n if the source is shorter (which is what C does, and what Doom's
 * lump names rely on).
 */
function strncpy(int $to, int $from, int $n): int
{
    if ($n <= 0)
        return $to;

    $text = bounded($from, $n);

    Machine::$memory->writeBytes($to, str_pad($text, $n, "\0"));

    return $to;
}

function strcmp(int $a, int $b): int
{
    return strcmp_bytes(Machine::$memory->readCString($a), Machine::$memory->readCString($b));
}

function strncmp(int $a, int $b, int $n): int
{
    return strcmp_bytes(bounded($a, $n), bounded($b, $n));
}

function strcasecmp(int $a, int $b): int
{
    return strcmp_bytes(\strtolower(Machine::$memory->readCString($a)), \strtolower(Machine::$memory->readCString($b)));
}

function strncasecmp(int $a, int $b, int $n): int
{
    return strcmp_bytes(\strtolower(bounded($a, $n)), \strtolower(bounded($b, $n)));
}

/**
 * What the C library gives for two strings: the sign of the first difference, as an unsigned byte comparison.
 */
function strcmp_bytes(string $a, string $b): int
{
    // NB: Not `<=>`, which compares two numeric strings as numbers
    return \strcmp($a, $b);
}

function memcpy(int $to, int $from, int $n): int
{
    Machine::$memory->memcpy($to, $from, $n);

    return $to;
}

function memmove(int $to, int $from, int $n): int
{
    Machine::$memory->memmove($to, $from, $n);

    return $to;
}

function memset(int $to, int $byte, int $n): int
{
    Machine::$memory->memset($to, $byte, $n);

    return $to;
}

function memcmp(int $a, int $b, int $n): int
{
    return Machine::$memory->memcmp($a, $b, $n);
}

function toupper(int $c): int
{
    return $c >= 97 && $c <= 122 ? $c - 32 : $c;
}

function tolower(int $c): int
{
    return $c >= 65 && $c <= 90 ? $c + 32 : $c;
}

// ---------------------------------------------------------------- allocation

/**
 * A real malloc always has some bytes after a block (its rounding up, and the next block's header), and programs depend on that
 * without knowing: Doom's IdentifyVersion allocates one byte too few for "%s/doomu.wad" and writes the terminator past the end,
 * which does nothing in glibc and, with exactly `n` bytes, damaged the next block whenever the length fell on a boundary.
 */
const MALLOC_SLACK = 8;

function malloc(int $n): int
{
    $address = Machine::$heap->allocate(max($n, 1) + MALLOC_SLACK, 8);

    Machine::$sizes[$address] = $n;

    return $address;
}

function calloc(int $count, int $size): int
{
    $address = malloc($count * $size);

    Machine::$memory->memset($address, 0, $count * $size);

    return $address;
}

function free(int $p): void
{
    if ($p !== 0)
    {
        Machine::$heap->free($p);
        unset(Machine::$sizes[$p]);
    }
}

function realloc(int $p, int $n): int
{
    if ($p === 0)
        return malloc($n);

    $old = Machine::$sizes[$p] ?? throw new RuntimeException(\sprintf('realloc of 0x%X, which malloc did not give', $p));
    $new = malloc($n);

    Machine::$memory->memcpy($new, $p, min($old, $n));
    free($p);

    return $new;
}

/**
 * Takes from the stack. A function that calls this gives the stack back on return (FunctionTranslator sees to that).
 */
function alloca(int $n): int
{
    Stack::$sp -= ($n + 15) & ~15;

    return Stack::$sp;
}

// ---------------------------------------------------------------- files

const O_RDONLY = 0;
const SEEK_SET = 0;
const SEEK_CUR = 1;
const SEEK_END = 2;

const O_WRONLY = 1;
const O_RDWR = 2;
const O_CREAT = 64;
const O_TRUNC = 512;

/**
 * Opens a file, and gives its descriptor (-1 if it can't be opened): for reading, or for writing with O_WRONLY or O_RDWR
 * (created with O_CREAT, emptied with O_TRUNC).
 */
function open(int $path, int $flags, int $mode = 0): int
{
    $name = Machine::$memory->readCString($path);
    $write = ($flags & 3) !== 0;

    if (!$write)
        $mode = 'rb';
    else if (($flags & O_TRUNC) !== 0 || (!is_file($name) && ($flags & O_CREAT) !== 0))
        $mode = ($flags & 3) === O_RDWR ? 'w+b' : 'wb';
    else
        $mode = 'r+b';

    $stream = ($write || is_file($name)) ? @\fopen($name, $mode) : false;

    if ($stream === false)
        return -1;

    $fd = 3;

    while (isset(Machine::$files[$fd]))
        $fd++;

    Machine::$files[$fd] = $stream;

    return $fd;
}

function close(int $fd): int
{
    if (!isset(Machine::$files[$fd]))
        return -1;

    \fclose(Machine::$files[$fd]);
    unset(Machine::$files[$fd]);

    return 0;
}

function read(int $fd, int $buffer, int $n): int
{
    $stream = Machine::$files[$fd] ?? null;

    if ($stream === null || $n < 0)
        return -1;

    $bytes = $n === 0 ? '' : (string) \fread($stream, $n);

    if ($bytes !== '')
        Machine::$memory->writeBytes($buffer, $bytes);

    return strlen_php($bytes);
}

function write(int $fd, int $buffer, int $n): int
{
    if ($n < 0)
        return -1;

    $bytes = $n === 0 ? '' : Machine::$memory->readBytes($buffer, $n);

    if ($fd === 1)
        print_out($bytes);
    else if ($fd === 2)
        \fwrite(STDERR, $bytes);
    else
    {
        $stream = Machine::$files[$fd] ?? null;

        if ($stream === null)
            return -1;

        \fwrite($stream, $bytes);
    }

    return $n;
}

function access(int $path, int $mode): int
{
    return is_readable(Machine::$memory->readCString($path)) ? 0 : -1;
}

function getchar(): int
{
    return -1;
}

function getenv(int $name): int
{
    $value = \getenv(Machine::$memory->readCString($name));

    return \is_string($value) ? Machine::cstring($value) : 0;
}

function fseek(int $file, int $offset, int $whence): int
{
    $stream = Machine::$streams[$file] ?? null;

    return $stream === null ? -1 : \fseek($stream, $offset, $whence);
}

function ftell(int $file): int
{
    $stream = Machine::$streams[$file] ?? null;

    return $stream === null ? -1 : (int) \ftell($stream);
}

function lseek(int $fd, int $offset, int $whence): int
{
    $stream = Machine::$files[$fd] ?? null;

    if ($stream === null || \fseek($stream, $offset, $whence) !== 0)
        return -1;

    return (int) \ftell($stream);
}

/**
 * The size of an open file: what Doom's filelength gets from fstat.
 */
function filelength(int $fd): int
{
    $stream = Machine::$files[$fd] ?? throw new RuntimeException("filelength of $fd, which isn't open");
    $stat = fstat($stream);

    return $stat === false ? -1 : $stat['size'];
}

function strlen_php(string $s): int
{
    return \strlen($s);
}

// ---------------------------------------------------------------- formatted output

/**
 * printf's formatting, over arguments that are ints (or doubles), where a %s one is an address of a C string.
 *
 * @param list<int|float> $arguments
 */
function format(int $format, array $arguments): string
{
    $template = Machine::$memory->readCString($format);
    $next = 0;

    return (string) preg_replace_callback('/%([-+ 0#]*)(\d+|\*)?(?:\.(\d+))?(hh|h|ll|l|z)?([diouxXcsp%])/', function (array $groups) use (&$next, $arguments): string
    {
        // NB: Groups that didn't take part are missing from the end, and empty in the middle
        $m = array_pad($groups, 6, '');

        if ($m[5] === '%')
            return '%';

        $width = $m[2];

        if ($width === '*')
            $width = (string) ($arguments[$next++] ?? 0);

        $value = $arguments[$next++] ?? 0;
        $flags = $m[1];
        $left = str_contains($flags, '-');
        $pad = str_contains($flags, '0') && !$left && $m[5] !== 's' ? '0' : ' ';

        $text = match ($m[5])
        {
            'd', 'i' => (string) (int) $value,
            'u' => (string) ((int) $value & 0xFFFFFFFF),
            'o' => decoct((int) $value & 0xFFFFFFFF),
            'x' => dechex((int) $value & 0xFFFFFFFF),
            'X' => strtoupper(dechex((int) $value & 0xFFFFFFFF)),
            'c' => chr((int) $value & 255),
            'p' => '0x' . dechex((int) $value & 0xFFFFFFFF),
            's' => $m[3] !== '' ? substr(Machine::$memory->readCString((int) $value), 0, (int) $m[3]) : Machine::$memory->readCString((int) $value),
            default => ''
        };

        // NB: For an integer the precision is the fewest digits: `%.3d` of 33 is 033
        if ($m[3] !== '' && in_array($m[5], ['d', 'i', 'u', 'o', 'x', 'X'], true))
        {
            $negative = $text !== '' && $text[0] === '-';
            $digits = $negative ? substr($text, 1) : $text;

            $text = ($negative ? '-' : '') . str_pad($digits, (int) $m[3], '0', STR_PAD_LEFT);
            $pad = ' ';
        }

        if (str_contains($flags, '+') && ($m[5] === 'd' || $m[5] === 'i') && (int) $value >= 0)
            $text = "+$text";

        $w = (int) $width;

        if ($w > \strlen($text))
        {
            if ($left)
                $text = str_pad($text, $w);
            else if ($pad === '0' && ($text[0] === '-' || $text[0] === '+'))
                $text = $text[0] . str_pad(substr($text, 1), $w - 1, '0', STR_PAD_LEFT);
            else
                $text = str_pad($text, $w, $pad, STR_PAD_LEFT);
        }

        return $text;
    }, $template);
}

function print_out(string $text): void
{
    Machine::$output .= $text;

    if (Machine::$echo)
        \fwrite(STDOUT, $text);
}

function printf(int $format, int|float ...$arguments): int
{
    $text = format($format, array_values($arguments));

    print_out($text);

    return \strlen($text);
}

function sprintf(int $to, int $format, int|float ...$arguments): int
{
    $text = format($format, array_values($arguments));

    Machine::$memory->writeBytes($to, $text . "\0");

    return \strlen($text);
}

// ---------------------------------------------------------------- streams

/** The standard streams, as the FILE pointers the C library would have given: addresses that are never dereferenced */
const C_STDIN = 1;
const C_STDOUT = 2;
const C_STDERR = 3;

/**
 * Streams opened with fopen: FILE pointer => the PHP stream. A FILE pointer is a small number here, not an address in memory.
 */
function fopen(int $path, int $mode): int
{
    $stream = @\fopen(Machine::$memory->readCString($path), Machine::$memory->readCString($mode));

    if ($stream === false)
        return 0;

    $file = 16;

    while (isset(Machine::$streams[$file]))
        $file += 16;

    Machine::$streams[$file] = $stream;

    return $file;
}

function fclose(int $file): int
{
    if (!isset(Machine::$streams[$file]))
        return -1;

    \fclose(Machine::$streams[$file]);
    unset(Machine::$streams[$file]);

    return 0;
}

function stream_write(int $file, string $bytes): void
{
    if ($file === C_STDOUT)
        print_out($bytes);
    else if ($file === C_STDERR)
        \fwrite(STDERR, $bytes);
    else
        \fwrite(Machine::$streams[$file] ?? throw new RuntimeException("Write to $file, which is not an open stream"), $bytes);
}

function fprintf(int $file, int $format, int|float ...$arguments): int
{
    $text = format($format, array_values($arguments));

    stream_write($file, $text);

    return \strlen($text);
}

function fputs(int $text, int $file): int
{
    stream_write($file, Machine::$memory->readCString($text));

    return 1;
}

function fwrite(int $buffer, int $size, int $count, int $file): int
{
    stream_write($file, Machine::$memory->readBytes($buffer, $size * $count));

    return $count;
}

function fread(int $buffer, int $size, int $count, int $file): int
{
    $stream = Machine::$streams[$file] ?? throw new RuntimeException("Read from $file, which is not an open stream");
    $length = $size * $count;
    $bytes = $length < 1 ? '' : (string) \fread($stream, $length);

    if ($bytes !== '')
        Machine::$memory->writeBytes($buffer, $bytes);

    return $size === 0 ? 0 : intdiv(\strlen($bytes), $size);
}

function fflush(int $file): int
{
    return 0;
}

// ---------------------------------------------------------------- conversions

/**
 * atoi: an optional sign and digits, after any white space, and 0 if there aren't any.
 */
function atoi(int $s): int
{
    preg_match('/^\s*([-+]?\d+)/', Machine::$memory->readCString($s), $m);

    return isset($m[1]) ? (((int) $m[1]) << 32) >> 32 : 0;
}

function strcat(int $to, int $from): int
{
    Machine::$memory->writeBytes($to + Machine::$memory->strlen($to), Machine::$memory->readCString($from) . "\0");

    return $to;
}

/**
 * Doom waits for the vertical blank (I_WaitVBL) by sleeping. Unless the clock is the wall's (for a viewer), it is a counter that
 * goes up when asked, so there is nothing to wait for.
 */
function usleep(int $microseconds): int
{
    if (Clock::$realTime)
        \usleep($microseconds);

    return 0;
}

function setbuf(int $file, int $buffer): void
{
}

function feof(int $file): int
{
    $stream = Machine::$streams[$file] ?? null;

    return $stream === null || \feof($stream) ? 1 : 0;
}

function mkdir(int $path, int $mode): int
{
    $name = Machine::$memory->readCString($path);

    return is_dir($name) || @\mkdir($name, 0777, true) ? 0 : -1;
}

// ---------------------------------------------------------------- scanf

/**
 * The part of scanf that a program like this uses: white space, literal characters, and %d %i %u %x %o %s %c and %[set] with
 * a width, an `h` or `l`, written through the pointers that follow. Gives how many were assigned (-1 if the input ended before
 * the first conversion) and how much of the input was used.
 *
 * @param list<int> $targets addresses in emulated memory
 * @return array{int, int}
 */
function scan(string $input, string $format, array $targets): array
{
    $memory = Machine::$memory;
    $at = 0;
    $assigned = 0;
    $next = 0;
    $length = \strlen($input);
    $skip = static function () use (&$at, $input, $length): void
    {
        while ($at < $length && \ctype_space($input[$at]))
            $at++;
    };

    for ($f = 0, $n = \strlen($format); $f < $n; $f++)
    {
        $c = $format[$f];

        if (\ctype_space($c))
        {
            $skip();

            continue;
        }

        if ($c !== '%')
        {
            if ($at >= $length || $input[$at] !== $c)
                return [$at >= $length && $assigned === 0 ? -1 : $assigned, $at];

            $at++;

            continue;
        }

        $f++;
        $width = '';

        while ($f < $n && \ctype_digit($format[$f]))
            $width .= $format[$f++];

        $max = $width === '' ? PHP_INT_MAX : (int) $width;
        $short = false;

        while ($f < $n && ($format[$f] === 'h' || $format[$f] === 'l'))
            $short = $format[$f++] === 'h';

        $kind = $format[$f] ?? '';

        if ($kind === '%')
        {
            $skip();

            if ($at >= $length || $input[$at] !== '%')
                return [$assigned, $at];

            $at++;

            continue;
        }

        if ($kind !== 'c' && $kind !== '[')
            $skip();

        if ($at >= $length)
            return [$assigned === 0 ? -1 : $assigned, $at];

        $target = $targets[$next] ?? throw new RuntimeException('scanf has more conversions than pointers');
        $text = '';

        if ($kind === 's')
        {
            while ($at < $length && !\ctype_space($input[$at]) && \strlen($text) < $max)
                $text .= $input[$at++];
        }
        else if ($kind === 'c')
        {
            $text = $input[$at++];
        }
        else if ($kind === '[')
        {
            $negate = ($format[$f + 1] ?? '') === '^';
            $f += $negate ? 2 : 1;
            $set = '';

            // NB: A ] first in the set is a member of it
            if (($format[$f] ?? '') === ']')
                $set .= $format[$f++];

            while ($f < $n && $format[$f] !== ']')
                $set .= $format[$f++];

            while ($at < $length && (\str_contains($set, $input[$at]) !== $negate) && \strlen($text) < $max)
                $text .= $input[$at++];
        }
        else
        {
            $pattern = match ($kind)
            {
                'x', 'X' => '/^[-+]?(0[xX])?[0-9a-fA-F]+/',
                'o' => '/^[-+]?[0-7]+/',
                'i' => '/^[-+]?(0[xX][0-9a-fA-F]+|[0-9]+)/',
                default => '/^[-+]?[0-9]+/'
            };

            if (\preg_match($pattern, \substr($input, $at, \min($max, $length - $at)), $m) !== 1)
                return [$assigned, $at];

            $at += \strlen($m[0]);
            $value = match ($kind)
            {
                'x', 'X' => (int) \hexdec(\ltrim($m[0], '+')),
                'o' => (int) \octdec(\ltrim($m[0], '+')),
                'i' => \preg_match('/^[-+]?0[xX]/', $m[0]) === 1 ? (int) \hexdec($m[0]) : (\preg_match('/^[-+]?0[0-7]+$/', $m[0]) === 1 ? (int) \octdec($m[0]) : (int) $m[0]),
                default => (int) $m[0]
            };

            if ($short)
                $memory->write16($target, $value);
            else
                $memory->write32($target, $value);

            $assigned++;
            $next++;

            continue;
        }

        if ($text === '' && $kind === '[')
            return [$assigned, $at];

        $memory->writeBytes($target, $kind === 'c' ? $text : $text . "\0");
        $assigned++;
        $next++;
    }

    return [$assigned, $at];
}

function sscanf(int $input, int $format, int ...$targets): int
{
    return scan(Machine::$memory->readCString($input), Machine::$memory->readCString($format), \array_values($targets))[0];
}

function fscanf(int $file, int $format, int ...$targets): int
{
    $stream = Machine::$streams[$file] ?? throw new RuntimeException("Scan from $file, which is not an open stream");
    $start = (int) \ftell($stream);
    $input = (string) \stream_get_contents($stream, 4096);
    [$assigned, $used] = scan($input, Machine::$memory->readCString($format), \array_values($targets));

    // NB: Only what was used is consumed
    \fseek($stream, $start + $used);

    return $assigned;
}
