<?php

use PerryRylance\PhpDoom\Exceptions\TransformException;
use PerryRylance\PhpDoom\Layout\Layouter;
use PerryRylance\PhpDoom\Log;

require_once 'vendor/autoload.php';

$flags = shell_exec('bash scripts/clang-flags.sh');

if (!is_string($flags))
    throw new TransformException("Couldn't run scripts/clang-flags.sh");

$arguments = array_values(array_filter(explode("\n", $flags), fn(string $line) => $line !== ''));

// NB: Warnings are for the AST dump. A probe is only interested in whether it compiles
$arguments []= '-w';

$report = (new Layouter($arguments, getenv('CLANG') ?: 'clang'))->run('build/index', 'build/probes');

Log::info(sprintf(
    'Laid out %d structs and unions with %d probes',
    count($report->layouts),
    $report->probes
));

foreach ($report->localRecords as $local)
    Log::info("Not probed, declared inside a function: $local");
