<?php

/**
 * Runs worker.php for every memory representation under every PHP mode, and prints ns per operation.
 *
 *   docker run --rm -v "$PWD/benchmarks:/app/benchmarks" php-doom php benchmarks/memory/run.php [parallelism]
 *
 * Every representation must produce the same results and the same final memory, or the benchmark is wrong
 * and says so.
 */

const ALL_REPS = ['string', 'string-bytes', 'string-static', 'array', 'array-words', 'words-static', 'words-globals', 'spl', 'spl-words', 'ffi'];

$only = isset($argv[2]) ? explode(',', $argv[2]) : ALL_REPS;
define('REPS', $only);

const MODES = [
    'no opcache' => ['-d', 'opcache.enable_cli=0'],
    'opcache' => ['-d', 'opcache.enable_cli=1', '-d', 'opcache.file_update_protection=0', '-d', 'opcache.jit=disable'],
    'JIT (function)' => ['-d', 'opcache.enable_cli=1', '-d', 'opcache.file_update_protection=0', '-d', 'opcache.jit=function', '-d', 'opcache.jit_buffer_size=128M'],
    'JIT (tracing)' => ['-d', 'opcache.enable_cli=1', '-d', 'opcache.file_update_protection=0', '-d', 'opcache.jit=tracing', '-d', 'opcache.jit_buffer_size=128M'],
];

$parallel = (int) ($argv[1] ?? 4);

$queue = [];

$modes = isset($argv[3]) ? array_intersect_key(MODES, array_flip(explode(',', $argv[3]))) : MODES;

foreach ($modes as $mode => $flags)
    foreach (REPS as $rep)
        $queue []= [$mode, $rep, $flags];

$running = [];
$results = [];

while ($queue !== [] || $running !== [])
{
    while ($queue !== [] && count($running) < $parallel)
    {
        [$mode, $rep, $flags] = array_shift($queue);

        $command = [PHP_BINARY, '-d', 'memory_limit=-1', ...$flags, __DIR__ . '/worker.php', $rep];
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);

        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);

        $running []= ['mode' => $mode, 'rep' => $rep, 'process' => $process, 'pipes' => $pipes, 'out' => '', 'err' => ''];
    }

    foreach ($running as $key => &$job)
    {
        $job['out'] .= (string) stream_get_contents($job['pipes'][1]);
        $job['err'] .= (string) stream_get_contents($job['pipes'][2]);

        $status = proc_get_status($job['process']);

        if ($status['running'])
            continue;

        $job['out'] .= (string) stream_get_contents($job['pipes'][1]);
        $job['err'] .= (string) stream_get_contents($job['pipes'][2]);

        proc_close($job['process']);

        $decoded = json_decode($job['out'], true);

        if (!is_array($decoded))
            fwrite(STDERR, "{$job['mode']} / {$job['rep']} failed:\n" . substr($job['err'] . $job['out'], 0, 600) . "\n");
        else
            $results[$job['mode']][$job['rep']] = $decoded;

        fwrite(STDERR, "done: {$job['mode']} / {$job['rep']}\n");

        unset($running[$key]);
    }

    unset($job);

    usleep(50000);
}

// Correctness: every result must agree
$reference = null;
$mismatches = 0;

foreach ($results as $mode => $reps)
    foreach ($reps as $rep => $result)
    {
        $reference ??= $result;

        foreach ($result['check'] as $name => $value)
            if ($value !== $reference['check'][$name] && !in_array($name, ['baseline'], true))
            {
                echo "MISMATCH $mode / $rep / $name: $value vs {$reference['check'][$name]}\n";
                $mismatches++;
            }

        if ($result['memory'] !== $reference['memory'])
        {
            echo "MISMATCH $mode / $rep: final memory differs\n";
            $mismatches++;
        }
    }

echo $mismatches === 0 ? "All representations agree on every result and on the final memory.\n\n" : "\n";

foreach ($results as $mode => $reps)
{
    echo "== $mode (ns per operation; lower is better)\n";
    printf("%-16s", '');

    foreach (REPS as $rep)
        printf("%14s", $rep);

    echo "\n";

    foreach (array_keys(reset($reps)['ns'] ?? []) as $workload)
    {
        printf("%-16s", $workload);

        $values = array_filter(array_map(fn(string $rep) => $reps[$rep]['ns'][$workload] ?? null, REPS));
        $best = $values === [] ? null : min($values);

        foreach (REPS as $rep)
        {
            $v = $reps[$rep]['ns'][$workload] ?? null;
            printf('%14s', $v === null ? '-' : ($v === $best ? "*$v" : (string) $v));
        }

        echo "\n";
    }

    printf("%-16s", 'RSS MB');

    foreach (REPS as $rep)
        printf('%14s', (string) ($reps[$rep]['rss_mb'] ?? '-'));

    echo "\n\n";
}
