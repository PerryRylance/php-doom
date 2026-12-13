<?php

// Translates the functions of the program: build/index/functions/<file>/<name>.json -> build/php/c/<file>.php
//
//   php translate.php [file ...]        the files by name (m_fixed m_random), or all
//
// A file is written only if every one of its functions translated. What is not translated yet is reported, by reason,
// because that list is the work that remains.

use PerryRylance\PhpDoom\Exceptions\TransformException;
use PerryRylance\PhpDoom\Log;
use PerryRylance\PhpDoom\Globals\FunctionTable;
use PerryRylance\PhpDoom\Translate\FunctionTableWriter;
use PerryRylance\PhpDoom\Translate\FunctionTranslator;
use PerryRylance\PhpDoom\Translate\IndexedEnvironment;

require_once 'vendor/autoload.php';

$environment = IndexedEnvironment::load('build/index');

$arguments = $_SERVER['argv'] ?? [];
$wanted = is_array($arguments) ? array_values(array_filter(array_slice($arguments, 1), 'is_string')) : [];

$directories = glob('build/index/functions/*', GLOB_ONLYDIR) ?: [];
sort($directories);

if (!is_dir('build/php/c') && !mkdir('build/php/c', 0777, true))
    throw new TransformException("Couldn't make build/php/c");

// NB: Files whose whole interface the platform layer provides (runtime/headless/), as the reference replaces them with reference/i_video.c
// and i_sound.c, and i_net.c here because its single-player path is all the game uses and the rest is sockets. Their functions are not translated
const REPLACED = ['i_video', 'i_sound', 'i_net'];

// NB: Functions the runtime wraps, as the reference's linker does with --wrap (tracing): the wrapper is Doom\NAME, hand-written,
// and the translated function is Doom\__real_NAME, which the wrapper calls
const WRAPPED = ['G_Ticker', 'P_Random', 'M_Random'];

$translated = 0;
$total = 0;

/** @var array<string, true> $static the PHP names of the functions that are private to their file */
$static = [];

/** @var array<string, list<string>> $failures reason => functions */
$failures = [];

$provided = 0;

/** @var array<string, string> $phpNames each function's name in the function table (its name in C) => its PHP name */
$phpNames = [];

/** @var array<string, array{string, string}> $pointerCalls the helpers for calls through function pointers that are needed */
$pointerCalls = [];

/** @var list<string> $everyFunction the name in C of every function, which is what the function table is made of */
$everyFunction = [];

/** @var array<string, array{source: string, defines: list<string>, calls: list<string>}> $files file => its PHP and what it defines and calls */
$files = [];

foreach ($directories as $directory)
{
    $file = basename($directory);

    if ($wanted !== [] && !in_array($file, $wanted, true))
        continue;

    $paths = glob("$directory/*.json") ?: [];
    sort($paths);

    $functions = [];
    $defines = [];
    $calls = [];
    $broken = false;

    foreach ($paths as $path)
    {
        $total++;
        $everyFunction []= basename($path, '.json');

        $json = json_decode((string) file_get_contents($path), true, 1024, JSON_THROW_ON_ERROR);

        if (!is_array($json))
            throw new TransformException("$path is not a function");

        /** @var array<string, mixed> $json */

        if (in_array($file, REPLACED, true))
        {
            $php = $environment->functionName($json);

            if (function_exists("Doom\\$php"))
            {
                $provided++;
                $phpNames[basename($path, '.json')] = $php;
            }

            // NB: What is not provided is private to a file that is replaced as a whole, or the closure check below finds it when a file calls it
            continue;
        }

        // NB: A function written by hand in runtime/ (the platform layer: what is done with files, sockets and windows) is used as it is
        if (!in_array(basename($path, '.json'), WRAPPED, true) && function_exists('Doom\\' . $environment->functionName($json)))
        {
            $provided++;
            $phpNames[basename($path, '.json')] = $environment->functionName($json);

            continue;
        }

        try
        {
            /** @var array<string, mixed> $json */
            $translator = new FunctionTranslator($environment);
            $source = $translator->translate($json, $file);
            $php = $environment->functionName($json);

            if ($php !== basename($path, '.json'))
                $static[$php] = true;

            $phpNames[basename($path, '.json')] = $php;

            if (in_array($php, WRAPPED, true))
            {
                $source = preg_replace('/^function ' . preg_quote($php, '/') . '\(/m', "function __real_$php(", $source, 1) ?? $source;
                $php = "__real_$php";
            }

            $functions []= $source;
            $defines []= $php;
            $calls = array_merge($calls, $translator->calls());
            $pointerCalls = array_merge($pointerCalls, $translator->pointerCalls());
            $translated++;
        }
        catch (TransformException $e)
        {
            $broken = true;

            // NB: "name, Kind (line n): what" is grouped by the what
            $reason = preg_match('/^[^:]*: (.*)$/s', $e->getMessage(), $m) === 1 ? $m[1] : $e->getMessage();
            $failures[$reason] []= basename($path, '.json');
        }
    }

    if ($broken || $functions === [])
        continue;

    $files[$file] = [
        'source' => "<?php\n\n// Generated by translate.php from $file.c. Do not edit.\n\ndeclare(strict_types=1);\n\nnamespace Doom;\n\n" . implode("\n", $functions),
        'defines' => $defines,
        'calls' => array_values(array_unique($calls))
    ];
}

// NB: A file is only written if what it calls exists: translated in another file that is itself written, or provided by hand in runtime/.
// Taking one file away can leave another calling it, so this goes on until nothing changes. A call into a file that was itself taken
// away is a consequence, not a cause, and is reported as waiting; what it calls that nobody has is the cause
$definedIn = [];

foreach ($files as $file => $entry)
    foreach ($entry['defines'] as $name)
        $definedIn[$name] = $file;

/** @var array<string, string> $waiting file => the file it waits on */
$waiting = [];

// NB: PHP's own constructs, which the translated code uses as C's functions
const BUILTIN = ['exit'];

do
{
    $changed = false;
    $available = [];

    foreach ($files as $entry)
        foreach ($entry['defines'] as $name)
            $available[$name] = true;

    foreach ($files as $file => $entry)
    {
        $missing = [];

        foreach ($entry['calls'] as $name)
            if (!str_starts_with($name, 'ptrcall_') && !in_array($name, BUILTIN, true) && !isset($available[$name]) && !function_exists("Doom\\$name"))
                $missing []= $name;

        if ($missing === [])
            continue;

        foreach ($missing as $name)
        {
            if (isset($definedIn[$name]))
                $waiting[$file] = $definedIn[$name];
            else
                $failures["calls $name, which is not translated or provided"] []= $file;
        }

        unset($files[$file]);
        $changed = true;
    }
}
while ($changed);

foreach (glob('build/php/c/*.php') ?: [] as $stale)
    if ($wanted === [] || in_array(basename($stale, '.php'), $wanted, true))
        unlink($stale);

foreach ($files as $file => $entry)
    if (file_put_contents("build/php/c/$file.php", $entry['source']) === false)
        throw new TransformException("Couldn't write build/php/c/$file.php");

$written = count($files);

// NB: The function table is written only when everything was translated, since a partial run doesn't know what the others did
if ($wanted === [])
{
    $available = [];

    foreach ($files as $entry)
        foreach ($entry['defines'] as $name)
            $available[$name] = true;

    $exists = [];

    foreach ($phpNames as $name => $php)
        if (isset($available[$php]) || function_exists("Doom\\$php"))
            $exists[$name] = $php;

    $source = (new FunctionTableWriter())->source(new FunctionTable($everyFunction), $exists, $pointerCalls, array_keys($static), "// Generated by translate.php. Do not edit. Load it after the translated files: the table is filled when it is loaded.\n\n");

    if (file_put_contents('build/php/Functions.php', $source) === false)
        throw new TransformException("Couldn't write build/php/Functions.php");

    Log::info(sprintf('Wrote build/php/Functions.php: %d of %d functions in the function table can be called, and %d helpers for calls through pointers', count($exists), count($everyFunction), count($pointerCalls)));
}

Log::info("Translated $translated of $total functions ($provided provided by hand); wrote $written files to build/php/c");

if ($waiting !== [])
{
    ksort($waiting);

    Log::info(sprintf('%d files are waiting on others: %s', count($waiting), implode(', ', array_keys($waiting))));
}

uasort($failures, fn(array $a, array $b) => count($b) <=> count($a));

foreach (array_slice($failures, 0, 80, true) as $reason => $names)
    Log::info(sprintf('  %4d  %s  (%s%s)', count($names), $reason, implode(', ', array_slice($names, 0, 3)), count($names) > 3 ? ', ...' : ''));
