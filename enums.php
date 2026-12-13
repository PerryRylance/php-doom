<?php

use PerryRylance\PhpDoom\Enum\EnumProber;
use PerryRylance\PhpDoom\Exceptions\TransformException;
use PerryRylance\PhpDoom\Log;

require_once 'vendor/autoload.php';

$flags = shell_exec('bash scripts/clang-flags.sh');

if (!is_string($flags))
    throw new TransformException("Couldn't run scripts/clang-flags.sh");

$arguments = array_values(array_filter(explode("\n", $flags), fn(string $line) => $line !== ''));

// NB: Warnings are for the AST dump. A probe is only interested in whether it compiles
$arguments []= '-w';

$enumerations = (new EnumProber($arguments, getenv('CLANG') ?: 'clang'))->run('build/index', 'build/probes/enums');

Log::info(sprintf(
    'Evaluated %d enumerators in %d enums',
    array_sum(array_map(fn($e) => count($e->constants), $enumerations)),
    count($enumerations)
));
