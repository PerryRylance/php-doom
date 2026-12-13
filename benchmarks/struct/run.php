<?php

/**
 * Runs worker.php for every variant, with and without the JIT, and prints ns per operation.
 *
 *   docker run --rm php-doom sh -c 'composer layout >/dev/null 2>&1 || composer build >/dev/null 2>&1; php benchmarks/struct/run.php'
 */

const MODES = [
    'opcache' => ['-d', 'opcache.enable_cli=1', '-d', 'opcache.file_update_protection=0', '-d', 'opcache.jit=disable'],
    'JIT (tracing)' => ['-d', 'opcache.enable_cli=1', '-d', 'opcache.file_update_protection=0', '-d', 'opcache.jit=tracing', '-d', 'opcache.jit_buffer_size=128M'],
];

$checksums = [];

foreach (MODES as $mode => $flags)
{
    echo "--- $mode\n";

    foreach (['arrays', 'inline', 'codec'] as $variant)
    {
        $out = shell_exec(escapeshellarg(PHP_BINARY) . ' -d memory_limit=-1 ' . implode(' ', array_map('escapeshellarg', $flags)) . ' ' . escapeshellarg(__DIR__ . '/worker.php') . ' ' . $variant . ' 2>&1');
        $data = json_decode((string) $out, true);

        if (!is_array($data))
        {
            echo "$variant failed: $out\n";
            continue;
        }

        printf("%-8s think %9.1f ns per mobj per tic    walk %9.1f ns per seg\n", $variant, $data['think_ns_per_mobj_tic'], $data['walk_ns_per_seg']);

        $checksums[$data['mobj_checksum'] . '/' . $data['walk_checksum']][] = "$mode/$variant";
    }
}

echo count($checksums) === 1 ? "\nAll variants agree.\n" : "\nCHECKSUMS DISAGREE: " . json_encode($checksums) . "\n";
