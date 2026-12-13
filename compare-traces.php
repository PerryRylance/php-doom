<?php

// Compares two traces (see reference/README.md): the reference's and the port's.
//
//   php compare-traces.php <expected> <actual>
//
// Exits 0 if they match, 1 if they differ, and prints where they first part ways.

use PerryRylance\PhpDoom\Trace\Trace;
use PerryRylance\PhpDoom\Trace\TraceComparer;

require __DIR__ . '/vendor/autoload.php';

/** @var list<string> $arguments */
$arguments = $_SERVER['argv'] ?? [];

if (count($arguments) !== 3)
{
    fwrite(STDERR, "usage: php compare-traces.php <expected> <actual>\n");
    exit(2);
}

$comparison = (new TraceComparer())->compare(Trace::load($arguments[1]), Trace::load($arguments[2]));

echo $comparison->report();

exit($comparison->matches() ? 0 : 1);
