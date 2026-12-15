<?php

// Plays the translated game, headless or in a window.
//
//   php play.php <demo> [trace file]    play a demo and write its trace (e.g. demo1, or the path of a .lmp), as the reference does
//   php play.php --display              play in a window on the X display in DISPLAY, in real time: with no demo given, Doom's own
//                                       attract loop (title, demos, credits) for ever
//   php play.php --display <demo>       the same, for one demo
//
// WAD       the IWAD (default: DOOM.WAD, the Ultimate Doom one, which is yours to mount; without it, the shareware one the image has)
// SCALE     how many times as big the window is as the game's 320x200 (default 2)
// TRACE_DIR where the trace goes if none is given (default: build/php-traces)
// PHPDOOM_DETAIL_TIC=<hex> adds the field-by-field state of that tic to the trace, as in the reference
//
// Needs `composer build`'s output. Compare a trace with the reference's: `php compare-traces.php reference.trace port.trace`.

use Doom\Clock;
use Doom\Image;
use Doom\Machine;
use Doom\Video;
use Doom\X11;
use PerryRylance\PhpDoom\Memory\Layout;

$root = __DIR__;

require "$root/vendor/autoload.php";

/** @var list<string> $argv */
$argv = $_SERVER['argv'] ?? [];
$arguments = array_slice($argv, 1);
$serve = false;
$positional = [];

while ($arguments !== [])
{
    $argument = array_shift($arguments);

    if ($argument === '--display')
        $serve = true;
    else
        $positional []= $argument;
}

$demo = $positional[0] ?? null;

if ($demo === null && !$serve)
{
    fwrite(STDERR, "usage: php play.php <demo> [trace file]\n       php play.php --display [demo]\n");
    exit(2);
}

try
{
    $iwad = Doom\Iwad::choose($root, getenv('WAD') ?: null);
}
catch (RuntimeException $exception)
{
    fwrite(STDERR, $exception->getMessage() . "\n");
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

// NB: The game looks for its WAD by name, in the directory it runs in. doomu.wad is how it knows the Ultimate Doom's fourth episode is there,
// doom1.wad that it is the shareware one (Doom\Iwad)
$run = sys_get_temp_dir() . '/phpdoom-' . getmypid();

mkdir($run);
symlink($iwad['path'], "$run/{$iwad['name']}");
register_shutdown_function(static function () use ($run, $iwad): void
{
    @unlink("$run/{$iwad['name']}");

    foreach (glob("$run/*") ?: [] as $file)
        @unlink($file);

    @rmdir($run);
});

// NB: `attract` is no demo: the game as it runs when it is started (the title, the demos, the credits), which is where keys are of use
$demoPath = $demo === null || $demo === 'attract' ? null : (is_file($demo) ? (string) realpath($demo) : $demo);

putenv("DOOMWADDIR=$run");
putenv("HOME=$run");

if ($trace !== null)
    putenv('PHPDOOM_TRACE=' . (str_starts_with($trace, '/') ? $trace : getcwd() . "/$trace"));

// NB: It runs in a directory of its own, so a relative path has to be made absolute first
if (is_string(getenv('PHPDOOM_INPUT')) && getenv('PHPDOOM_INPUT') !== '')
    putenv('PHPDOOM_INPUT=' . realpath((string) getenv('PHPDOOM_INPUT')));

chdir($run);

Machine::boot(new Layout(Image::END - Image::START, 256 * 1024, Layout::ZONE + 2 * 1024 * 1024));
Image::load(Machine::$memory);

$words = ['doom', '-config', "$run/doom.cfg"];

if ($demoPath !== null)
    array_push($words, '-playdemo', $demoPath);

if ($serve)
{
    try
    {
        $screen = new X11(Doom\SCREENWIDTH, Doom\SCREENHEIGHT, max(1, (int) (getenv('SCALE') ?: 2)));
        $screen->onKey(Video::postKey(...));

        Video::$screen = $screen;
    }
    catch (RuntimeException $e)
    {
        fwrite(STDERR, $e->getMessage() . "\n");
        exit(1);
    }

    Clock::$realTime = true;

    // NB: docker stop is SIGTERM and Ctrl-C is SIGINT, and a process that is PID 1 in a container has no default for either
    if (function_exists('pcntl_async_signals'))
    {
        pcntl_async_signals(true);
        pcntl_signal(SIGTERM, static fn() => exit(0));
        pcntl_signal(SIGINT, static fn() => exit(0));
    }

    fwrite(STDERR, $demoPath === null ? "Playing the attract loop (close the window or Ctrl-C to stop)\n" : "Playing $demoPath\n");
}

// NB: The game's own argc and argv, in its memory
$emulated = Doom\malloc((count($words) + 1) * 4);

foreach ($words as $i => $word)
    Machine::$memory->write32($emulated + $i * 4, Machine::cstring($word));

Machine::$memory->write32($emulated + count($words) * 4, 0);

$started = microtime(true);

try
{
    Doom\main(count($words), $emulated);
}
catch (Doom\ScreenClosed)
{
    fwrite(STDERR, "The window was closed\n");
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
