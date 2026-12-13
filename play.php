<?php

// Plays a demo through the translated game, headless, and writes the trace (the PHP counterpart of scripts/run-reference.sh).
//
//   php play.php <demo> [trace file]       e.g. demo1, or the path of a .lmp
//
// WAD  the IWAD (default: DOOM.WAD, the Ultimate Doom one; not in the repository, so mount it)
// TRACE_DIR is where the trace goes if none is given (default: build/php-traces)
// PHPDOOM_DETAIL_TIC=<hex> adds the field-by-field state of that tic to the trace, as in the reference
//
// Needs `composer build`'s output. Compare the trace with the reference's: `php compare-traces.php reference.trace port.trace`.

use Doom\Image;
use Doom\Machine;
use PerryRylance\PhpDoom\Memory\Layout;

$root = __DIR__;

require "$root/vendor/autoload.php";

/** @var list<string> $arguments */
$arguments = $_SERVER['argv'] ?? [];
$demo = $arguments[1] ?? null;

if ($demo === null)
{
    fwrite(STDERR, "usage: php play.php <demo> [trace file]\n");
    exit(2);
}

$wad = getenv('WAD') ?: "$root/DOOM.WAD";

if (!is_file($wad))
{
    fwrite(STDERR, "No WAD at $wad. Mount it, or set WAD=\n");
    exit(1);
}

$trace = isset($arguments[2])
    ? $arguments[2]
    : (getenv('TRACE_DIR') ?: "$root/build/php-traces") . '/' . basename($demo, '.lmp') . '.trace';

if (!is_dir(dirname($trace)) && !mkdir(dirname($trace), 0777, true))
{
    fwrite(STDERR, "Couldn't make " . dirname($trace) . "\n");
    exit(1);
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

$demoPath = is_file($demo) ? (string) realpath($demo) : $demo;

putenv("DOOMWADDIR=$run");
putenv("HOME=$run");
putenv('PHPDOOM_TRACE=' . (str_starts_with($trace, '/') ? $trace : getcwd() . "/$trace"));
chdir($run);

Machine::boot(new Layout(Image::END - Image::START, 256 * 1024, Layout::ZONE + 2 * 1024 * 1024));
Image::load(Machine::$memory);

$words = ['doom', '-playdemo', $demoPath, '-config', "$run/doom.cfg"];
$argv = Doom\malloc((count($words) + 1) * 4);

foreach ($words as $i => $word)
    Machine::$memory->write32($argv + $i * 4, Machine::cstring($word));

Machine::$memory->write32($argv + count($words) * 4, 0);

$started = microtime(true);

try
{
    Doom\main(count($words), $argv);
}
catch (Throwable $e)
{
    fwrite(STDERR, get_class($e) . ': ' . $e->getMessage() . "\n  at " . basename($e->getFile()) . ':' . $e->getLine() . "\n");

    foreach (array_slice($e->getTrace(), 0, 12) as $frame)
        fwrite(STDERR, '    ' . ($frame['function']) . (isset($frame['line']) ? ' (' . basename((string) ($frame['file'] ?? '')) . ':' . $frame['line'] . ')' : '') . "\n");

    exit(1);
}

fwrite(STDERR, sprintf("%s: %.1f s\n", basename($trace), microtime(true) - $started));
