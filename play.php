<?php

// Plays the translated game, headless or to a viewer.
//
//   php play.php <demo> [trace file]    play a demo and write its trace (e.g. demo1, or the path of a .lmp), as the reference does
//   php play.php --serve [port]         wait for a viewer to connect to the port (default 5900, or PORT), then play to it in real
//                                       time: with no demo given, Doom's own attract loop (title, demos, credits) for ever
//   php play.php --serve <demo>         the same, for one demo
//
// WAD       the IWAD (default: DOOM.WAD, the Ultimate Doom one; not in the repository, so mount it)
// TRACE_DIR where the trace goes if none is given (default: build/php-traces)
// PHPDOOM_DETAIL_TIC=<hex> adds the field-by-field state of that tic to the trace, as in the reference
//
// Needs `composer build`'s output. Compare a trace with the reference's: `php compare-traces.php reference.trace port.trace`.
// The viewer protocol is in runtime/Link.php.

use Doom\Clock;
use Doom\Image;
use Doom\Link;
use Doom\Machine;
use Doom\Video;
use PerryRylance\PhpDoom\Memory\Layout;

$root = __DIR__;

require "$root/vendor/autoload.php";

/** @var list<string> $argv */
$argv = $_SERVER['argv'] ?? [];
$arguments = array_slice($argv, 1);
$serve = false;
$port = (int) (getenv('PORT') ?: 5900);
$positional = [];

while ($arguments !== [])
{
    $argument = array_shift($arguments);

    if ($argument === '--serve')
    {
        $serve = true;

        if (isset($arguments[0]) && ctype_digit($arguments[0]))
            $port = (int) array_shift($arguments);
    }
    else
        $positional []= $argument;
}

$demo = $positional[0] ?? null;

if ($demo === null && !$serve)
{
    fwrite(STDERR, "usage: php play.php <demo> [trace file]\n       php play.php --serve [port] [demo]\n");
    exit(2);
}

$wad = getenv('WAD') ?: "$root/DOOM.WAD";

if (!is_file($wad))
{
    fwrite(STDERR, "No WAD at $wad. Mount it, or set WAD=\n");
    exit(1);
}

$trace = null;

if (!$serve || isset($positional[1]))
{
    $trace = $positional[1] ?? (getenv('TRACE_DIR') ?: "$root/build/php-traces") . '/' . basename((string) $demo, '.lmp') . '.trace';

    if (!is_dir(dirname($trace)) && !mkdir(dirname($trace), 0777, true))
    {
        fwrite(STDERR, "Couldn't make " . dirname($trace) . "\n");
        exit(1);
    }
}

// NB: Any warning or notice in the translated code is a bug in it (an undefined key, a type juggled), so it stops the run
set_error_handler(static function (int $severity, string $message, string $file, int $line): bool
{
    // NB: Not one that the code asked to have silenced with @
    if ((error_reporting() & $severity) === 0)
        return false;

    throw new ErrorException($message, 0, $severity, $file, $line);
});

foreach (['Structs', 'Enums', 'Image', 'Globals'] as $file)
    require "$root/build/php/$file.php";

foreach (glob("$root/build/php/c/*.php") ?: [] as $file)
    require $file;

require "$root/build/php/Functions.php";

// NB: The game looks for its WAD by name, in the directory it runs in. doomu.wad is how it knows the Ultimate Doom's fourth episode is there
$run = sys_get_temp_dir() . '/phpdoom-' . getmypid();

mkdir($run);
symlink((string) realpath($wad), "$run/doomu.wad");
register_shutdown_function(static function () use ($run): void
{
    @unlink("$run/doomu.wad");

    foreach (glob("$run/*") ?: [] as $file)
        @unlink($file);

    @rmdir($run);
});

$demoPath = $demo === null ? null : (is_file($demo) ? (string) realpath($demo) : $demo);

putenv("DOOMWADDIR=$run");
putenv("HOME=$run");

if ($trace !== null)
    putenv('PHPDOOM_TRACE=' . (str_starts_with($trace, '/') ? $trace : getcwd() . "/$trace"));

chdir($run);

Machine::boot(new Layout(Image::END - Image::START, 256 * 1024, Layout::ZONE + 2 * 1024 * 1024));
Image::load(Machine::$memory);

$words = ['doom', '-config', "$run/doom.cfg"];

if ($demoPath !== null)
    array_push($words, '-playdemo', $demoPath);

if ($serve)
{
    $link = new Link(Doom\SCREENWIDTH, Doom\SCREENHEIGHT);
    $link->listen('0.0.0.0', $port);

    fwrite(STDERR, "Waiting for a viewer on port $port\n");
    $link->wait();

    Video::$link = $link;
    Clock::$realTime = true;

    // NB: docker stop is SIGTERM and Ctrl-C is SIGINT, and a process that is PID 1 in a container has no default for either
    if (function_exists('pcntl_async_signals'))
    {
        pcntl_async_signals(true);
        pcntl_signal(SIGTERM, static fn() => exit(0));
        pcntl_signal(SIGINT, static fn() => exit(0));
    }

    fwrite(STDERR, $demoPath === null ? "Viewer connected: playing the attract loop (Ctrl-C to stop)\n" : "Viewer connected: playing $demoPath\n");
}
$argv = Doom\malloc((count($words) + 1) * 4);

foreach ($words as $i => $word)
    Machine::$memory->write32($argv + $i * 4, Machine::cstring($word));

Machine::$memory->write32($argv + count($words) * 4, 0);

$started = microtime(true);

try
{
    Doom\main(count($words), $argv);
}
catch (Doom\ViewerGone)
{
    fwrite(STDERR, "The viewer disconnected\n");
    exit(0);
}
catch (Throwable $e)
{
    fwrite(STDERR, get_class($e) . ': ' . $e->getMessage() . "\n  at " . basename($e->getFile()) . ':' . $e->getLine() . "\n");

    foreach (array_slice($e->getTrace(), 0, 12) as $frame)
        fwrite(STDERR, '    ' . ($frame['function']) . (isset($frame['line']) ? ' (' . basename((string) ($frame['file'] ?? '')) . ':' . $frame['line'] . ')' : '') . "\n");

    exit(1);
}

fwrite(STDERR, sprintf("%s: %.1f s\n", $trace === null ? 'played' : basename($trace), microtime(true) - $started));
