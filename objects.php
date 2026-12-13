<?php

use PerryRylance\PhpDoom\Elf\ElfObject;
use PerryRylance\PhpDoom\Elf\ObjectCompiler;
use PerryRylance\PhpDoom\Exceptions\TransformException;
use PerryRylance\PhpDoom\Globals\GlobalCollector;
use PerryRylance\PhpDoom\Log;

require_once 'vendor/autoload.php';

$flags = shell_exec('bash scripts/clang-flags.sh');

if (!is_string($flags))
    throw new TransformException("Couldn't run scripts/clang-flags.sh");

$arguments = array_values(array_filter(explode("\n", $flags), fn(string $line) => $line !== ''));

if (!is_dir('build/objects') && !mkdir('build/objects', 0777, true))
    throw new TransformException("Couldn't make build/objects");

$compiler = new ObjectCompiler($arguments, getenv('CLANG') ?: 'clang');

$sources = glob('external/doom/linuxdoom-1.10/*.c') ?: [];

$symbols = 0;
$bytes = 0;

foreach ($sources as $source)
{
    $object = 'build/objects/' . basename($source, '.c') . '.o';

    $compiler->compile($source, $object);

    foreach (ElfObject::parse((string) file_get_contents($object))->dataSymbols() as $symbol)
    {
        $symbols++;
        $bytes += $symbol->size;
    }
}

Log::info(sprintf('Compiled %d objects with %d data symbols (%d bytes)', count($sources), $symbols, $bytes));

// NB: Every data symbol the compiler made has to be a variable the index knows about, and the other way round is reported
$match = (new GlobalCollector('external/doom/linuxdoom-1.10'))->collect('build/index', 'build/objects');

Log::info(sprintf(
    'Matched %d variables to data symbols; %d variables have no storage (extern and never defined, or unused statics)',
    count($match->data),
    count($match->undefined)
));

// NB: Every file has its own unused `static const char rcsid[]`, which isn't worth a line each
$unused = 0;

foreach ($match->undefined as $variable)
{
    if ($variable->name === 'rcsid')
        $unused++;
    else
        Log::info('  no storage: ' . ($variable->function === null ? '' : "$variable->function.") . $variable->name);
}

if ($unused > 0)
    Log::info("  no storage: $unused unused static rcsid strings");

if ($match->unmatchedSymbols !== [])
{
    foreach ($match->unmatchedSymbols as $symbol)
        Log::info("  no variable: $symbol");

    throw new TransformException(count($match->unmatchedSymbols) . ' data symbols in the objects are not in the index');
}
