<?php

use PerryRylance\PhpDoom\Log;
use PerryRylance\PhpDoom\Reduce\Reducer;

require_once 'vendor/autoload.php';

$report = (new Reducer(['external/doom/linuxdoom-1.10/']))->run('build/ast/*.ast.json', 'build/index');

Log::info(sprintf(
    "Reduced %d translation units to %d declarations (from %d seen), %d functions and %d initialisers, %.1f MB, peak memory %.0f MB",
    $report->translationUnits,
    $report->declarations,
    $report->declarationsSeen,
    $report->functions,
    $report->initialisers,
    $report->bytes / 1e6,
    $report->peakMemory / 1e6
));

if ($report->variants !== [])
{
    Log::info(count($report->variants) . ' declarations differed between translation units:');

    foreach (array_slice($report->variants, 0, 20, true) as $identity => $count)
        Log::info("  $identity ($count)");

    exit(1);
}
