<?php

/**
 * What does it cost, per call, to get at the memory array from inside a function? Each function reads one word.
 *
 *   php -d opcache.enable_cli=1 -d opcache.file_update_protection=0 -d opcache.jit=tracing -d opcache.jit_buffer_size=128M benchmarks/memory/prologue.php
 */

class Mem { public static array $M = []; }

$GLOBALS['M'] = array_fill(0, 2097152, 7);
Mem::$M = &$GLOBALS['M'];

function viaGlobalsRef(int $p): int { $M = &$GLOBALS['M']; return $M[$p >> 2]; }
function viaGlobalStatement(int $p): int { global $M; return $M[$p >> 2]; }
function viaStaticRef(int $p): int { $M = &Mem::$M; return $M[$p >> 2]; }
function viaStaticDirect(int $p): int { return Mem::$M[$p >> 2]; }
function viaGlobalsDirect(int $p): int { return $GLOBALS['M'][$p >> 2]; }
function viaParameter(array &$M, int $p): int { return $M[$p >> 2]; }
function none(int $p): int { return $p >> 2; }

// Several accesses, to see where binding starts to pay
function fiveViaRef(int $p): int { $M = &$GLOBALS['M']; return $M[$p >> 2] + $M[($p + 4) >> 2] + $M[($p + 8) >> 2] + $M[($p + 12) >> 2] + $M[($p + 16) >> 2]; }
function fiveViaStatic(int $p): int { return Mem::$M[$p >> 2] + Mem::$M[($p + 4) >> 2] + Mem::$M[($p + 8) >> 2] + Mem::$M[($p + 12) >> 2] + Mem::$M[($p + 16) >> 2]; }
function twoViaRef(int $p): int { $M = &$GLOBALS['M']; return $M[$p >> 2] + $M[($p + 4) >> 2]; }
function twoViaStatic(int $p): int { return Mem::$M[$p >> 2] + Mem::$M[($p + 4) >> 2]; }

$n = 3_000_000;

function measure(string $label, callable $run, int $n): void
{
    $run(200000);

    $best = INF;

    for ($i = 0; $i < 3; $i++)
    {
        $t = hrtime(true);
        $run($n);
        $best = min($best, hrtime(true) - $t);
    }

    printf("%-28s %6.1f ns per call\n", $label, $best / $n);
}

measure('no memory access (floor)', function (int $n) { $s = 0; for ($i = 0; $i < $n; $i++) $s += none($i & 0xFFFF); return $s; }, $n);
measure('$M = &$GLOBALS[...]', function (int $n) { $s = 0; for ($i = 0; $i < $n; $i++) $s += viaGlobalsRef($i & 0xFFFF); return $s; }, $n);
measure('global $M;', function (int $n) { $s = 0; for ($i = 0; $i < $n; $i++) $s += viaGlobalStatement($i & 0xFFFF); return $s; }, $n);
measure('$M = &Mem::$M', function (int $n) { $s = 0; for ($i = 0; $i < $n; $i++) $s += viaStaticRef($i & 0xFFFF); return $s; }, $n);
measure('Mem::$M[...] (no bind)', function (int $n) { $s = 0; for ($i = 0; $i < $n; $i++) $s += viaStaticDirect($i & 0xFFFF); return $s; }, $n);
measure('$GLOBALS[..][...] (no bind)', function (int $n) { $s = 0; for ($i = 0; $i < $n; $i++) $s += viaGlobalsDirect($i & 0xFFFF); return $s; }, $n);
measure('array &$M parameter', function (int $n) { $s = 0; $m = &$GLOBALS['M']; for ($i = 0; $i < $n; $i++) $s += viaParameter($m, $i & 0xFFFF); return $s; }, $n);

echo "\n";

measure('2 reads, bound reference', function (int $n) { $s = 0; for ($i = 0; $i < $n; $i++) $s += twoViaRef($i & 0xFFFF); return $s; }, $n);
measure('2 reads, static property', function (int $n) { $s = 0; for ($i = 0; $i < $n; $i++) $s += twoViaStatic($i & 0xFFFF); return $s; }, $n);
measure('5 reads, bound reference', function (int $n) { $s = 0; for ($i = 0; $i < $n; $i++) $s += fiveViaRef($i & 0xFFFF); return $s; }, $n);
measure('5 reads, static property', function (int $n) { $s = 0; for ($i = 0; $i < $n; $i++) $s += fiveViaStatic($i & 0xFFFF); return $s; }, $n);
