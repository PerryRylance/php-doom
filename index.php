<?php

use PerryRylance\PhpDoom\Index\VariableIndexer;
use PerryRylance\PhpDoom\Log;

require_once 'vendor/autoload.php';

$report = (new VariableIndexer())->run('build/index');

Log::info(sprintf(
    'Indexed %d variables from %d functions and %d initialisers: %d tier 1, %d tier 2, %d tier 3. Peak memory %.0f MB',
    count($report->variables),
    $report->functions,
    $report->initialisers,
    $report->tiers[1],
    $report->tiers[2],
    $report->tiers[3],
    $report->peakMemory / 1e6
));
