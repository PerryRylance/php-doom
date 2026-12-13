<?php

/**
 * Runs every workload against ONE memory representation and prints the results as JSON.
 * Started by run.php, once per representation and per PHP mode, so that nothing (JIT traces, heap state)
 * leaks from one to another.
 *
 *   php worker.php <representation>
 *
 * The code under test is generated, then included from a file, because the JIT only compiles files and
 * what's measured should be what the translator would emit: accessor expressions inlined into the loop.
 */

const ARENA = 8 * 1024 * 1024;

class Mem
{
    public static mixed $M = '';
    public static mixed $u8 = null;
    public static mixed $i16 = null;
    public static mixed $i32 = null;
    public static mixed $keep = null;
}

/**
 * Each representation says how to spell the memory operations. `p` is always a simple variable where it is used
 * more than once. W32 and W8 are statements, the rest expressions.
 *
 * @return array<string, string>
 */
function spec(string $rep): array
{
    $bytesR16 = '((((ord($M[p]) | (ord($M[p + 1]) << 8)) << 48) >> 48))';
    $bytesR32 = '((((ord($M[p]) | (ord($M[p + 1]) << 8) | (ord($M[p + 2]) << 16) | (ord($M[p + 3]) << 24)) << 32) >> 32))';

    $stringWrite = [
        'W8' => '$M[p] = chr((v) & 255)',
        'W32' => '{ $_v = (v); $M[p] = chr($_v & 255); $M[p + 1] = chr(($_v >> 8) & 255); $M[p + 2] = chr(($_v >> 16) & 255); $M[p + 3] = chr(($_v >> 24) & 255); }',
        'MEMCPY' => '$M = substr_replace($M, substr($M, s, n), d, n)',
        'MEMSET' => '$M = substr_replace($M, str_repeat(chr((v) & 255), n), d, n)',
        'DUMP' => 'return $M;',
    ];

    $arrR16 = '((((($M[p]) | ($M[p + 1] << 8)) << 48) >> 48))';
    $arrR32 = '(((($M[p] | ($M[p + 1] << 8) | ($M[p + 2] << 16) | ($M[p + 3] << 24)) << 32) >> 32))';

    $arrayBytes = [
        'PROLOGUE' => '$M = &$GLOBALS[\'M\'];',
        'R8' => '$M[p]',
        'W8' => '$M[p] = (v) & 255',
        'R16' => $arrR16,
        'R32' => $arrR32,
        'R32U' => $arrR32,
        'W32' => '{ $_v = (v); $M[p] = $_v & 255; $M[p + 1] = ($_v >> 8) & 255; $M[p + 2] = ($_v >> 16) & 255; $M[p + 3] = ($_v >> 24) & 255; }',
        'MEMCPY' => 'array_splice($M, d, n, array_slice($M, s, n))',
        'MEMSET' => 'array_splice($M, d, n, array_fill(0, n, (v) & 255))',
        'DUMP' => '$o = \'\'; foreach (array_chunk($M, 65536) as $c) $o .= pack(\'C*\', ...$c); return $o;',
    ];

    $words = [
        'PROLOGUE' => '$M = &$GLOBALS[\'M\'];',
        'R8' => '(($M[(p) >> 2] >> (((p) & 3) << 3)) & 255)',
        'W8' => '{ $_i = (p) >> 2; $_s = ((p) & 3) << 3; $M[$_i] = ((($M[$_i] & ~(255 << $_s)) | (((v) & 255) << $_s)) << 32) >> 32; }',
        'R16' => '(((($M[(p) >> 2] >> (((p) & 2) << 3)) & 0xFFFF) << 48) >> 48)',
        'R32' => '$M[(p) >> 2]',
        'R32U' => '(((p) & 3) === 0 ? $M[(p) >> 2] : (((((($M[(p) >> 2] >> (((p) & 3) << 3)) & (0xFFFFFFFF >> (((p) & 3) << 3))) | ($M[((p) >> 2) + 1] << (32 - (((p) & 3) << 3)))) << 32) >> 32)))',
        'W32' => '$M[(p) >> 2] = ((v) << 32) >> 32',
        'MEMCPY' => '{ $_n = (n) >> 2; $_d = (d) >> 2; $_s = (s) >> 2; for ($_k = 0; $_k < $_n; $_k++) $M[$_d + $_k] = $M[$_s + $_k]; }',
        'MEMSET' => '{ $_n = (n) >> 2; $_d = (d) >> 2; $_w = ((((v) & 255) * 0x01010101) << 32) >> 32; for ($_k = 0; $_k < $_n; $_k++) $M[$_d + $_k] = $_w; }',
        'DUMP' => '$o = \'\'; foreach (array_chunk($M, 65536) as $c) $o .= pack(\'l*\', ...$c); return $o;',
    ];

    $splLoopCopy = [
        'MEMCPY' => 'for ($_k = 0; $_k < (n); $_k++) $M[(d) + $_k] = $M[(s) + $_k]',
        'MEMSET' => 'for ($_k = 0; $_k < (n); $_k++) $M[(d) + $_k] = (v) & 255',
    ];

    return match ($rep)
    {
        'string' => [
            'PROLOGUE' => '$M = &$GLOBALS[\'M\'];',
            'R8' => 'ord($M[p])',
            'R16' => 'unpack(\'s\', $M, p)[1]',
            'R32' => 'unpack(\'l\', $M, p)[1]',
            'R32U' => 'unpack(\'l\', $M, p)[1]',
        ] + $stringWrite,

        'string-bytes' => [
            'PROLOGUE' => '$M = &$GLOBALS[\'M\'];',
            'R8' => 'ord($M[p])',
            'R16' => $bytesR16,
            'R32' => $bytesR32,
            'R32U' => $bytesR32,
        ] + $stringWrite,

        // The same as 'string-bytes', but the string lives in a static property rather than behind a local reference
        'string-static' => array_map(fn(string $code) => str_replace('$M', 'Mem::$M', $code), [
            'PROLOGUE' => '',
            'R8' => 'ord($M[p])',
            'R16' => $bytesR16,
            'R32' => $bytesR32,
            'R32U' => $bytesR32,
        ] + $stringWrite),

        'array' => $arrayBytes,
        'array-words' => $words,

        // The words held in a static property, and reached through $GLOBALS, rather than behind a local reference
        'words-static' => array_map(fn(string $code) => str_replace('$M', 'Mem::$M', $code), ['PROLOGUE' => ''] + $words),
        'words-globals' => array_map(fn(string $code) => str_replace('$M', '$GLOBALS[\'M\']', $code), ['PROLOGUE' => ''] + $words),

        'spl' => [
            'PROLOGUE' => '$M = $GLOBALS[\'M\'];',
            'MEMCPY' => $splLoopCopy['MEMCPY'],
            'MEMSET' => $splLoopCopy['MEMSET'],
            'DUMP' => '$o = \'\'; foreach (array_chunk($M->toArray(), 65536) as $c) $o .= pack(\'C*\', ...$c); return $o;',
        ] + $arrayBytes,

        'spl-words' => [
            'PROLOGUE' => '$M = $GLOBALS[\'M\'];',
            'DUMP' => '$o = \'\'; foreach (array_chunk($M->toArray(), 65536) as $c) $o .= pack(\'l*\', ...$c); return $o;',
            'MEMCPY' => 'for ($_k = 0; $_k < (n) >> 2; $_k++) $M[((d) >> 2) + $_k] = $M[((s) >> 2) + $_k]',
            'MEMSET' => 'for ($_k = 0; $_k < (n) >> 2; $_k++) $M[((d) >> 2) + $_k] = ((((v) & 255) * 0x01010101) << 32) >> 32',
        ] + $words,

        'ffi' => [
            'PROLOGUE' => '$u8 = Mem::$u8; $i16 = Mem::$i16; $i32 = Mem::$i32;',
            'R8' => '$u8[p]',
            'W8' => '$u8[p] = (v) & 255',
            'R16' => '$i16[(p) >> 1]',
            'R32' => '$i32[(p) >> 2]',
            'R32U' => '((($u8[p] | ($u8[p + 1] << 8) | ($u8[p + 2] << 16) | ($u8[p + 3] << 24)) << 32) >> 32)',
            'W32' => '$i32[(p) >> 2] = ((v) << 32) >> 32',
            'MEMCPY' => 'FFI::memcpy(FFI::addr($u8[d]), FFI::addr($u8[s]), n)',
            'MEMSET' => 'FFI::memset(FFI::addr($u8[d]), (v) & 255, n)',
            'DUMP' => 'return FFI::string($u8, ' . ARENA . ');',
        ],

        default => throw new RuntimeException("Unknown representation $rep"),
    };
}

/**
 * Where in the arena things live (bytes).
 */
const TEX = 2 * 1024 * 1024;       // a 128 byte texture column source
const CMAP = TEX + 4096;           // a 256 byte colormap
const SCREEN = 3 * 1024 * 1024;    // a 320x200 screen
const OBJECTS = 4 * 1024 * 1024;   // 1000 objects of 64 bytes
const COPY_SRC = 5 * 1024 * 1024;
const COPY_DST = 6 * 1024 * 1024;

/**
 * name => [operations per call, the body]. The body is a function of $reps and returns an int. R8(...) and friends are
 * expanded per representation. The same loop and arithmetic is in every one of them, so differences are the memory.
 *
 * @return array<string, array{int, string}>
 */
function workloads(): array
{
    $reps = fn(int $ops, int $per) => max(1, intdiv($ops, $per));

    return [
        'baseline' => [65536 * 32, '
            $sum = 0;
            for ($r = 0; $r < ' . 32 . '; $r++)
                for ($i = 0; $i < 65536; $i++) { $a = 4096 + $i; $sum += $a & 255; }
            return $sum;'],

        'u8_read' => [65536 * 32, '
            $sum = 0;
            for ($r = 0; $r < 32; $r++)
                for ($i = 0; $i < 65536; $i++) { $a = 4096 + $i; $sum += R8($a); }
            return $sum;'],

        'u8_write' => [65536 * 32, '
            for ($r = 0; $r < 32; $r++)
                for ($i = 0; $i < 65536; $i++) { $a = 1048576 + $i; W8($a, $i + $r); }
            return 0;'],

        'i16_read' => [32768 * 64, '
            $sum = 0;
            for ($r = 0; $r < 64; $r++)
                for ($i = 0; $i < 32768; $i++) { $a = 8192 + ($i << 1); $sum += R16($a); }
            return $sum;'],

        'i32_read' => [16384 * 128, '
            $sum = 0;
            for ($r = 0; $r < 128; $r++)
                for ($i = 0; $i < 16384; $i++) { $a = 8192 + ($i << 2); $sum += R32($a); }
            return $sum;'],

        'i32_write' => [16384 * 128, '
            for ($r = 0; $r < 128; $r++)
                for ($i = 0; $i < 16384; $i++) { $a = 1114112 + ($i << 2); W32($a, ($i * 2654435761) + $r); }
            return 0;'],

        'i32_unaligned' => [16384 * 64, '
            $sum = 0;
            for ($r = 0; $r < 64; $r++)
                for ($i = 0; $i < 16384; $i++) { $a = 8193 + ($i << 2); $sum += R32U($a); }
            return $sum;'],

        'column' => [16800 * 120, '
            $sum = 0;
            for ($r = 0; $r < 120; $r++)
                for ($col = 0; $col < 100; $col++)
                {
                    $frac = $col << 12; $step = 0x9000;
                    for ($y = 16; $y < 184; $y++)
                    {
                        $s = ' . TEX . ' + (($frac >> 16) & 127);
                        $c = R8($s);
                        $k = ' . CMAP . ' + $c;
                        $px = R8($k);
                        $d = ' . SCREEN . ' + $y * 320 + $col;
                        W8($d, $px);
                        $frac += $step;
                    }
                }
            return $sum;'],

        'struct_update' => [9000 * 230, '
            for ($r = 0; $r < 230; $r++)
                for ($n = 0; $n < 1000; $n++)
                {
                    $o = ' . OBJECTS . ' + ($n << 6);
                    $q = $o + 12; $x = R32($o); $m = R32($q); W32($o, $x + $m);
                    $p = $o + 4; $q = $o + 16; $x = R32($p); $m = R32($q); W32($p, $x + $m);
                    $p = $o + 8; $q = $o + 20; $x = R32($p); $m = R32($q); W32($p, $x + $m);
                }
            return 0;'],

        'memcpy_bulk' => [64000 * 40, '
            for ($r = 0; $r < 40; $r++) MEMCPY(' . COPY_DST . ', ' . COPY_SRC . ', 64000);
            return 0;'],

        'memset_bulk' => [64000 * 40, '
            for ($r = 0; $r < 40; $r++) MEMSET(' . COPY_DST . ', $r, 64000);
            return 0;'],

        'memcpy_loop' => [64000 * 8, '
            for ($r = 0; $r < 8; $r++)
                for ($i = 0; $i < 64000; $i++) { $s = ' . COPY_SRC . ' + $i; $d = ' . COPY_DST . ' + 65536 + $i; $v = R8($s); W8($d, $v); }
            return 0;'],

        'call_u8_read' => [65536 * 8, '
            $sum = 0;
            for ($r = 0; $r < 8; $r++)
                for ($i = 0; $i < 65536; $i++) $sum += mem_r8(4096 + $i);
            return $sum;'],
    ];
}

function splitArguments(string $text): array
{
    $args = [];
    $depth = 0;
    $start = 0;

    for ($i = 0, $n = strlen($text); $i < $n; $i++)
    {
        $c = $text[$i];

        if ($c === '(' || $c === '[')
            $depth++;
        elseif ($c === ')' || $c === ']')
            $depth--;
        elseif ($c === ',' && $depth === 0)
        {
            $args []= trim(substr($text, $start, $i - $start));
            $start = $i + 1;
        }
    }

    $args []= trim(substr($text, $start));

    return $args;
}

/**
 * Expands R8(...) and so on, innermost first.
 *
 * @param array<string, string> $spec
 */
function expand(string $code, array $spec): string
{
    $names = ['R8' => ['p'], 'W8' => ['p', 'v'], 'R16' => ['p'], 'R32' => ['p'], 'R32U' => ['p'], 'W32' => ['p', 'v'], 'MEMCPY' => ['d', 's', 'n'], 'MEMSET' => ['d', 'v', 'n']];

    while (preg_match('/\b(R8|W8|R16|R32U|R32|W32|MEMCPY|MEMSET)\(/', $code, $m, PREG_OFFSET_CAPTURE))
    {
        $macro = $m[1][0];
        $open = $m[0][1] + strlen($m[0][0]);

        // Find the matching close paren
        $depth = 1;

        for ($i = $open; $depth > 0; $i++)
        {
            if ($code[$i] === '(') $depth++;
            elseif ($code[$i] === ')') $depth--;
        }

        $inner = substr($code, $open, $i - 1 - $open);
        $args = splitArguments($inner);

        // Expand any macro inside the arguments first: they only contain constants and variables, so just recurse
        $args = array_map(fn(string $a) => expand($a, $spec), $args);

        $template = $spec[$macro] ?? throw new RuntimeException("No $macro");

        // NB: Placeholders are bare words. Skip anything in quotes, e.g. the 's' in unpack('s', ...)
        $pattern = '/\'[^\']*\'|\b(p|v|d|s|n)\b/';

        foreach ($names[$macro] as $k => $placeholder)
        {
            $uses = preg_match_all($pattern, $template, $found) === false ? 0 : count(array_filter($found[1], fn(string $f) => $f === $placeholder));

            // NB: Evaluated more than once, so must be something cheap and without side effects
            if ($uses > 1 && preg_match('/^(\$[a-z_]+|\d+)$/', $args[$k]) !== 1)
                throw new RuntimeException("$macro needs a simple variable for '$placeholder', got {$args[$k]}");
        }

        $replacement = preg_replace_callback($pattern, function (array $mm) use ($names, $macro, $args) {
            if (!isset($mm[1]))
                return $mm[0];

            $k = array_search($mm[1], $names[$macro], true);

            return $k === false ? $mm[0] : $args[$k];
        }, $template);

        // NB: Only replace identifiers that are the whole placeholder, not parts of $M, $_v and so on
        $code = substr($code, 0, $m[0][1]) . $replacement . substr($code, $i);
    }

    return $code;
}

function generate(string $rep): string
{
    $spec = spec($rep);
    $spec += ['PROLOGUE' => '', 'DUMP' => ''];

    $php = "<?php\n";

    foreach (workloads() as $name => [$ops, $body])
    {
        $php .= "function w_$name(): int\n{\n    {$spec['PROLOGUE']}\n    " . expand($body, $spec) . "\n}\n\n";
    }

    // The accessor as a function, to see what a call costs
    $php .= "function mem_r8(int \$p): int\n{\n    {$spec['PROLOGUE']}\n    return " . expand('R8($p)', $spec) . ";\n}\n\n";
    $php .= "function dump(): string\n{\n    {$spec['PROLOGUE']}\n    {$spec['DUMP']}\n}\n";

    return $php;
}

function initialMemory(): string
{
    mt_srand(12345);

    $pattern = '';

    for ($i = 0; $i < 4096; $i++)
        $pattern .= chr(mt_rand(0, 255));

    // NB: Some of the arena is varied by the position so that no two blocks are the same
    return str_repeat($pattern, ARENA / 4096);
}

function install(string $rep): void
{
    $bytes = initialMemory();

    switch ($rep)
    {
        case 'string':
        case 'string-bytes':
            $GLOBALS['M'] = $bytes;

            break;

        case 'string-static':
            Mem::$M = $bytes;

            break;

        case 'array':
            $GLOBALS['M'] = array_values(unpack('C*', $bytes) ?: []);

            break;

        case 'array-words':
        case 'words-globals':
            $GLOBALS['M'] = array_values(unpack('l*', $bytes) ?: []);

            break;

        case 'words-static':
            Mem::$M = array_values(unpack('l*', $bytes) ?: []);

            break;

        case 'spl':
            $GLOBALS['M'] = SplFixedArray::fromArray(array_values(unpack('C*', $bytes) ?: []));

            break;

        case 'spl-words':
            $GLOBALS['M'] = SplFixedArray::fromArray(array_values(unpack('l*', $bytes) ?: []));

            break;

        case 'ffi':
            $u8 = FFI::new('uint8_t[' . ARENA . ']');
            FFI::memcpy($u8, $bytes, ARENA);

            Mem::$keep = $u8;
            Mem::$u8 = $u8;
            Mem::$i16 = FFI::cast('int16_t[' . (ARENA / 2) . ']', $u8);
            Mem::$i32 = FFI::cast('int32_t[' . (ARENA / 4) . ']', $u8);

            break;
    }
}

function rss(): int
{
    return preg_match('/VmRSS:\s+(\d+)/', (string) file_get_contents('/proc/self/status'), $m) === 1 ? (int) $m[1] : 0;
}

$rep = $argv[1] ?? throw new RuntimeException('Usage: worker.php <representation>');

$before = rss();
install($rep);
$after = rss();

$file = sys_get_temp_dir() . '/phpdoom-bench-' . getmypid() . '.php';
file_put_contents($file, generate($rep));
require $file;

$jit = function_exists('opcache_get_status') ? (opcache_get_status(false)['jit']['on'] ?? false) : false;
$results = ['jit' => $jit, 'rep' => $rep, 'rss_mb' => round(($after - $before) / 1024, 1), 'ns' => [], 'check' => []];

foreach (workloads() as $name => [$ops, $body])
{
    $fn = "w_$name";

    // One run to warm up (and for the JIT to notice the loop), then the timed ones
    $check = $fn();
    $best = INF;

    for ($i = 0; $i < 3; $i++)
    {
        $t = hrtime(true);
        $check = $fn();
        $best = min($best, hrtime(true) - $t);
    }

    $results['ns'][$name] = round($best / $ops, 2);
    $results['check'][$name] = $check;
}

$results['memory'] = md5(dump());

unlink($file);

echo json_encode($results), "\n";
