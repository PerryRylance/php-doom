<?php

/**
 * Step 14: what does it cost to touch struct fields in the shapes Doom does, with the struct codec, with inline
 * offsets into the word memory (what the emitter would write), and with plain PHP arrays (the tier 2 ceiling)?
 *
 *   php benchmarks/struct/worker.php <variant>      (needs build/index/layouts.json, i.e. composer layout)
 *
 * Prints JSON. The code under test is generated and included from a file so that the JIT sees it. Every variant
 * must produce the same checksums, or the benchmark says so.
 */

require __DIR__ . '/../../vendor/autoload.php';

use PerryRylance\PhpDoom\Layout\Layouts;
use PerryRylance\PhpDoom\Memory\Access;
use PerryRylance\PhpDoom\Memory\Memory;
use PerryRylance\PhpDoom\Struct\StructCodec;

$variant = $argv[1] ?? 'inline';

const MOBJS = 1000;
const SEGS = 2000;
const VERTEXES = 1000;
const MOBJ_BASE = 4096;
const VERTEX_BASE = 4096 + 1000 * 156 + 64;
const SEG_BASE = VERTEX_BASE + 1000 * 8;

$layouts = Layouts::load(__DIR__ . '/../../build/index/layouts.json');
$codec = new StructCodec($layouts);
$o = fn(string $record, string $field): int => $layouts->offsetof($record, $field);

// NB: Deterministic contents, the same for every variant
mt_srand(14);
$memory = new Memory(1 << 20, 4096);
$mobjs = [];
$vertexes = [];
$segs = [];

for ($i = 0; $i < MOBJS; $i++)
{
    $m = ['x' => mt_rand(-2 ** 20, 2 ** 20), 'y' => mt_rand(-2 ** 20, 2 ** 20), 'z' => 0, 'momx' => mt_rand(-5000, 5000), 'momy' => mt_rand(-5000, 5000), 'momz' => mt_rand(-100, 100), 'tics' => mt_rand(0, 40000)];
    $mobjs[$i] = $m;
    $codec->write($memory, 'mobj_t', MOBJ_BASE + $i * 156, $m);
}

for ($i = 0; $i < VERTEXES; $i++)
{
    $vertexes[$i] = ['x' => mt_rand(-2 ** 24, 2 ** 24), 'y' => mt_rand(-2 ** 24, 2 ** 24)];
    $codec->write($memory, 'vertex_t', VERTEX_BASE + $i * 8, $vertexes[$i]);
}

for ($i = 0; $i < SEGS; $i++)
{
    $segs[$i] = ['v1' => mt_rand(0, VERTEXES - 1), 'v2' => mt_rand(0, VERTEXES - 1), 'angle' => mt_rand(0, 2 ** 31 - 1)];
    $codec->write($memory, 'seg_t', SEG_BASE + $i * 32, ['v1' => VERTEX_BASE + $segs[$i]['v1'] * 8, 'v2' => VERTEX_BASE + $segs[$i]['v2'] * 8, 'angle' => $segs[$i]['angle']]);
}

$mx = $o('mobj_t', 'x'); $my = $o('mobj_t', 'y'); $mz = $o('mobj_t', 'z');
$mmx = $o('mobj_t', 'momx'); $mmy = $o('mobj_t', 'momy'); $mmz = $o('mobj_t', 'momz'); $mt = $o('mobj_t', 'tics');
$sv1 = $o('seg_t', 'v1'); $sv2 = $o('seg_t', 'v2'); $sa = $o('seg_t', 'angle');

$checksumMobjs = <<<'PHP'
$sum = 0;
for ($i = 0; $i < MOBJS; $i++)
    $sum = ($sum * 31 + %s) & 0xFFFFFFFFFFFF;
return $sum;
PHP;

// Generated workloads: function think(tics): void, function checkMobjs(): int, function walk(frames): int
$code = "<?php\n";

switch ($variant)
{
    case 'inline':
        $r = fn(string $a) => Access::read32s($a);
        $w = fn(string $a, string $v) => Access::write32($a, $v);

        $code .= "function think(int \$tics): void {\n" . Access::prologue() . "\n";
        $code .= "for (\$t = 0; \$t < \$tics; \$t++) { for (\$p = " . MOBJ_BASE . ", \$e = " . (MOBJ_BASE + MOBJS * 156) . "; \$p < \$e; \$p += 156) {\n";
        $code .= $w("\$p + $mx", $r("\$p + $mx") . ' + ' . $r("\$p + $mmx")) . "\n";
        $code .= $w("\$p + $my", $r("\$p + $my") . ' + ' . $r("\$p + $mmy")) . "\n";
        $code .= $w("\$p + $mz", $r("\$p + $mz") . ' + ' . $r("\$p + $mmz")) . "\n";
        $code .= "if (" . $r("\$p + $mt") . " > 0) " . $w("\$p + $mt", $r("\$p + $mt") . ' - 1') . "\n";
        $code .= "} } }\n";
        $code .= "function checkMobjs(): int {\n" . Access::prologue() . "\n\$sum = 0;\nfor (\$p = " . MOBJ_BASE . ", \$e = " . (MOBJ_BASE + MOBJS * 156) . "; \$p < \$e; \$p += 156)\n";
        $code .= "\$sum = (\$sum * 31 + " . $r("\$p + $mx") . " + 7 * " . $r("\$p + $my") . " + 13 * " . $r("\$p + $mz") . " + 17 * " . $r("\$p + $mt") . ") & 0xFFFFFFFFFFFF;\nreturn \$sum;\n}\n";
        $code .= "function walk(int \$frames): int {\n" . Access::prologue() . "\n\$sum = 0;\n";
        $code .= "for (\$f = 0; \$f < \$frames; \$f++) for (\$s = " . SEG_BASE . ", \$e = " . (SEG_BASE + SEGS * 32) . "; \$s < \$e; \$s += 32) {\n";
        $code .= "\$a = " . $r("\$s + $sv1") . "; \$b = " . $r("\$s + $sv2") . ";\n";
        $code .= "\$dx = " . $r('$b') . " - " . $r('$a') . "; \$dy = " . $r('$b + 4') . " - " . $r('$a + 4') . ";\n";
        $code .= "\$sum = (\$sum + (\$dx ^ \$dy) + " . $r("\$s + $sa") . ") & 0xFFFFFFFFFFFF;\n} return \$sum;\n}\n";
        break;

    case 'arrays':
        $code .= "function think(int \$tics): void {\nglobal \$MOBJS;\n";
        $code .= "for (\$t = 0; \$t < \$tics; \$t++) { foreach (\$MOBJS as &\$m) {\n";
        $code .= "\$m['x'] = ((\$m['x'] + \$m['momx']) << 32) >> 32; \$m['y'] = ((\$m['y'] + \$m['momy']) << 32) >> 32; \$m['z'] = ((\$m['z'] + \$m['momz']) << 32) >> 32;\n";
        $code .= "if (\$m['tics'] > 0) \$m['tics'] = ((\$m['tics'] - 1) << 32) >> 32;\n} unset(\$m); } }\n";
        $code .= "function checkMobjs(): int {\nglobal \$MOBJS;\n\$sum = 0;\nforeach (\$MOBJS as \$m)\n\$sum = (\$sum * 31 + \$m['x'] + 7 * \$m['y'] + 13 * \$m['z'] + 17 * \$m['tics']) & 0xFFFFFFFFFFFF;\nreturn \$sum;\n}\n";
        $code .= "function walk(int \$frames): int {\nglobal \$SEGS, \$VERTEXES;\n\$sum = 0;\n";
        $code .= "for (\$f = 0; \$f < \$frames; \$f++) foreach (\$SEGS as \$s) {\n\$a = \$VERTEXES[\$s['v1']]; \$b = \$VERTEXES[\$s['v2']];\n";
        $code .= "\$sum = (\$sum + ((\$b['x'] - \$a['x']) ^ (\$b['y'] - \$a['y'])) + \$s['angle']) & 0xFFFFFFFFFFFF;\n} return \$sum;\n}\n";
        break;

    case 'codec':
        $code .= "function think(int \$tics): void {\nglobal \$CODEC, \$MEMORY;\n";
        $code .= "for (\$t = 0; \$t < \$tics; \$t++) for (\$p = " . MOBJ_BASE . ", \$e = " . (MOBJ_BASE + MOBJS * 156) . "; \$p < \$e; \$p += 156) {\n";
        $code .= "\$m = \$CODEC->read(\$MEMORY, 'mobj_t', \$p);\n";
        $code .= "\$set = ['x' => \$m['x'] + \$m['momx'], 'y' => \$m['y'] + \$m['momy'], 'z' => \$m['z'] + \$m['momz']];\n";
        $code .= "if (\$m['tics'] > 0) \$set['tics'] = \$m['tics'] - 1;\n";
        $code .= "foreach (\$set as \$k => \$v) \$set[\$k] = ((\$v << 32) >> 32);\n\$CODEC->write(\$MEMORY, 'mobj_t', \$p, \$set);\n} }\n";
        $code .= "function checkMobjs(): int {\nglobal \$CODEC, \$MEMORY;\n\$sum = 0;\nfor (\$p = " . MOBJ_BASE . ", \$e = " . (MOBJ_BASE + MOBJS * 156) . "; \$p < \$e; \$p += 156) {\n\$m = \$CODEC->read(\$MEMORY, 'mobj_t', \$p);\n";
        $code .= "\$sum = (\$sum * 31 + \$m['x'] + 7 * \$m['y'] + 13 * \$m['z'] + 17 * \$m['tics']) & 0xFFFFFFFFFFFF;\n}\nreturn \$sum;\n}\n";
        $code .= "function walk(int \$frames): int {\nglobal \$CODEC, \$MEMORY;\n\$sum = 0;\n";
        $code .= "for (\$f = 0; \$f < \$frames; \$f++) for (\$p = " . SEG_BASE . ", \$e = " . (SEG_BASE + SEGS * 32) . "; \$p < \$e; \$p += 32) {\n";
        $code .= "\$s = \$CODEC->read(\$MEMORY, 'seg_t', \$p); \$a = \$CODEC->read(\$MEMORY, 'vertex_t', \$s['v1']); \$b = \$CODEC->read(\$MEMORY, 'vertex_t', \$s['v2']);\n";
        $code .= "\$sum = (\$sum + ((\$b['x'] - \$a['x']) ^ (\$b['y'] - \$a['y'])) + \$s['angle']) & 0xFFFFFFFFFFFF;\n} return \$sum;\n}\n";
        break;

    default:
        fwrite(STDERR, "Unknown variant $variant\n");
        exit(1);
}

$MOBJS = $mobjs;
$SEGS = $segs;
$VERTEXES = $vertexes;
$CODEC = $codec;
$MEMORY = $memory;
$GLOBALS['MOBJS'] = $mobjs;
$GLOBALS['SEGS'] = $segs;
$GLOBALS['VERTEXES'] = $vertexes;
$GLOBALS['CODEC'] = $codec;
$GLOBALS['MEMORY'] = $memory;

// NB: file_update_protection=0 is needed for the JIT to take a file that was only just written
$file = sys_get_temp_dir() . '/phpdoom-struct-bench-' . $variant . '-' . getmypid() . '.php';
file_put_contents($file, $code);
require $file;
unlink($file);

$scale = $variant === 'codec' ? 0.02 : 1.0;
$thinkTics = max(1, (int) (400 * $scale));
$walkFrames = max(1, (int) (200 * $scale));

$time = function (callable $f, int $items): array {
    $f();                          // warm up (and let the JIT see it)
    $start = hrtime(true);
    $result = $f();
    return [(hrtime(true) - $start) / $items, $result];
};

// NB: The checksum is of the state after warm-up plus the timed run, so both must run the same number of tics everywhere
$tics = $thinkTics;
[$thinkNs] = $time(function () use ($tics) { think($tics); return 0; }, $tics * MOBJS);

// Same total tics for every variant, so the checksums can be compared: top up the rest untimed
$done = 2 * $thinkTics;
if ($done < 800)
    think(800 - $done);

[$walkNs, $walkSum] = $time(fn() => walk($walkFrames), $walkFrames * SEGS);

// NB: walk() is read-only, so its checksum doesn't depend on how many frames ran, only on being the same sum per frame
$perFrame = walk(1);

echo json_encode([
    'variant' => $variant,
    'think_ns_per_mobj_tic' => round($thinkNs, 1),
    'walk_ns_per_seg' => round($walkNs, 1),
    'mobj_checksum' => checkMobjs(),
    'walk_checksum' => $perFrame,
]), "\n";
