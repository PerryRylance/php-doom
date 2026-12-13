<?php

namespace Tests\Unit\Translate;

use PerryRylance\PhpDoom\Exceptions\TransformException;
use PerryRylance\PhpDoom\Translate\CType;
use PerryRylance\PhpDoom\Translate\Environment;
use PerryRylance\PhpDoom\Translate\FunctionTableWriter;
use PerryRylance\PhpDoom\Translate\FunctionTranslator;
use PerryRylance\PhpDoom\Translate\TypeKind;

/**
 * Runs C functions natively (clang, i386, the flags the reference build uses) and as translated PHP, over the same inputs, and
 * returns what each printed. A function is called with every combination of a few awkward values for each of its parameters'
 * types: zero, one, minus one, the edges of the type, powers of two around them, and some ordinary numbers.
 *
 * The same inputs go in the same order and results are printed the same way, so the two outputs are compared as text.
 */
final class Differential
{
    private const POOLS = [
        's8' => [0, 1, -1, 2, 127, -128, 100, -100],
        'u8' => [0, 1, 2, 127, 128, 200, 255],
        's16' => [0, 1, -1, 255, 256, 32767, -32768, 12345, -12345, 1000],
        'u16' => [0, 1, 255, 256, 32767, 32768, 65535, 12345, 1000],
        's32' => [0, 1, -1, 2, 3, 7, 14, 15, 16, 31, 255, 256, 0x7FFF, -0x8000, 0x8000, 65535, 65536, 0x7FFFFFFF, -0x7FFFFFFF - 1, 12345, -12345, 0x12345678, -0x12345678, 1000000, -1000000],
        'u32' => [0, 1, 2, 3, 31, 255, 256, 65535, 65536, 0x7FFFFFFF, 0x80000000, 0xFFFFFFFF, 12345, 0xDEADBEEF, 1000000, 0x12345678],
        's64' => [0, 1, -1, 0x7FFFFFFF, -0x80000000, 0x80000000, 0xFFFFFFFF, 0x100000000, PHP_INT_MAX, PHP_INT_MIN, 0x123456789ABCDEF, -0x123456789ABCDEF, 3037000499, 3037000500, -3037000500, 1000000007],
        'f64' => [0.0, 1.0, -1.0, 0.5, 1.5, -1.5, 2.9999999, 123456.789, 1e9, -1e9, 2147483647.0, -2147483648.0, 65536.0, 0.1, -0.7, 4294967295.0, 4294967296.0],
    ];

    /** @var array<string, list<list<int|float>>> */
    private array $extra = [];

    /** @var list<string> */
    private array $exclusive = [];

    /** @var array<string, array{list<CType>, CType}> name => parameter types and return type */
    private array $signatures = [];

    public function __construct(private Environment $environment, private string $clang = 'clang') {}

    /**
     * @param list<array<string, mixed>> $functions FunctionDecl nodes
     * @param string $prelude C that declares the functions, or defines them (`#include "x.c"`)
     * @param list<string> $sources more C files to compile and link
     * @param list<string> $arguments extra clang arguments
     * @param string $php the translated functions' PHP, appended with `namespace Doom;` above it, if not given they are translated here
     * @param array<string, list<list<int|float>>> $extra more argument lists to call a function with, after the usual combinations
     * @param list<string> $exclusive functions that are called only with their extra rows
     * @param list<string> $hidden functions that are translated, because others call them, but not driven themselves
     * @return array{list<string>, list<string>} what the native program printed, and what the PHP did
     */
    public function run(array $functions, string $prelude, array $sources = [], array $arguments = [], ?string $php = null, string|\Closure $setup = '', array $extra = [], array $exclusive = [], array $hidden = []): array
    {
        $this->extra = $extra;
        $this->exclusive = $exclusive;

        $translator = new FunctionTranslator($this->environment);
        $source = "<?php\n\ndeclare(strict_types=1);\n\nnamespace Doom;\n\n";

        foreach ($functions as $function)
        {
            $name = $function['name'] ?? null;

            if (!is_string($name))
                throw new TransformException('A function has no name');

            if (!in_array($name, $hidden, true))
                $this->signatures[$name] = $this->signature($function);

            $source .= $translator->translate($function) . "\n";
        }

        // NB: Pointers to functions index a table, which is part of what the functions are run against
        if ($this->environment instanceof FixtureEnvironment)
        {
            $names = [];

            foreach ($functions as $function)
                if (is_string($function['name'] ?? null))
                    $names[$function['name']] = $function['name'];

            $generated = (new FunctionTableWriter())->source($this->environment->functionTable(), $names, $translator->pointerCalls(), [], '', true);
            $source .= explode("namespace Doom;\n", $generated, 2)[1];
        }

        $native = $this->native($prelude, $sources, $arguments);

        $file = tempnam(sys_get_temp_dir(), 'semantics') ?: throw new TransformException('No temp file');
        file_put_contents($file, $php ?? $source);

        // NB: For looking at what was translated when a test fails
        if (is_string(getenv('PHPDOOM_DUMP')) && getenv('PHPDOOM_DUMP') !== '')
            file_put_contents((string) getenv('PHPDOOM_DUMP'), $php ?? $source);

        try
        {
            require $file;
        }
        finally
        {
            unlink($file);
        }

        if ($setup instanceof \Closure)
            $setup();
        else if ($setup !== '')
            eval($setup);

        return [$native, $this->translated()];
    }

    /**
     * @param array<string, mixed> $function
     * @return array{list<CType>, CType}
     */
    private function signature(array $function): array
    {
        $types = $this->environment->types();
        $parameters = [];

        foreach (is_array($function['inner'] ?? null) ? $function['inner'] : [] as $child)
            if (is_array($child) && ($child['kind'] ?? null) === 'ParmVarDecl')
            {
                /** @var array<string, mixed> $type */
                $type = $child['type'];
                $parameters []= CType::fromNode($type, $types);
            }

        /** @var array{qualType: string} $type */
        $type = $function['type'];

        if (preg_match('/^(.*?)\s*\(.*\)$/', $type['qualType'], $m) !== 1)
            throw new TransformException('Not a function type: ' . $type['qualType']);

        return [$parameters, CType::parse($m[1], $types)];
    }

    private function pool(CType $type): string
    {
        if ($type->isFloat())
            return 'f64';

        return ($type->signed ? 's' : 'u') . $type->bits;
    }

    /**
     * @param string $pool
     * @param int $arity how many parameters there are: with more, fewer values, so the combinations stay a few thousand
     * @return list<int|float>
     */
    private function values(string $pool, int $arity): array
    {
        $values = self::POOLS[$pool];

        if ($arity >= 3)
            return array_values(array_filter($values, fn($v, $i) => $i % 3 === 0, ARRAY_FILTER_USE_BOTH));

        return $values;
    }

    /**
     * @return list<list<int|float>> every combination, the first parameter varying slowest
     */
    private function combinations(CType ...$parameters): array
    {
        $combinations = [[]];

        foreach ($parameters as $parameter)
        {
            $next = [];

            foreach ($combinations as $combination)
                foreach ($this->values($this->pool($parameter), count($parameters)) as $value)
                    $next []= [...$combination, $value];

            $combinations = $next;
        }

        return $combinations;
    }

    // ---------------------------------------------------------------- the C side

    /**
     * @param list<string> $sources
     * @param list<string> $arguments
     * @return list<string>
     */
    private function native(string $prelude, array $sources, array $arguments): array
    {
        $c = "#include <stdio.h>\n#include <string.h>\n#include <math.h>\n$prelude\n";
        $c .= <<<'C'
static void pi(long long v) { printf(" %lld", v); }
static void pu(unsigned long long v) { printf(" %llu", v); }
static void pd(double v)
{
    unsigned long long bits;

    if (isnan(v)) { printf(" nan"); return; }

    memcpy(&bits, &v, 8);
    printf(" %016llx", bits);
}

int main(void)
{

C;

        foreach ($this->signatures as $name => [$parameters, $return])
        {
            $c .= "    /* $name */\n    {\n";
            $indent = '        ';
            $arguments_ = [];
            $prints = '';

            // NB: A function listed as exclusive is only called with the rows it was given
            if (!in_array($name, $this->exclusive, true))
            {
                foreach ($parameters as $i => $parameter)
                {
                    $pool = $this->pool($parameter);
                    $values = array_map(fn($v) => $this->literal($v, $pool), $this->values($pool, count($parameters)));
                    $ctype = $this->ctype($parameter);

                    $c .= "$indent" . ($pool === 'f64' ? 'static const double' : ($parameter->signed ? 'static const long long' : 'static const unsigned long long')) . " p$i" . '[] = {' . implode(', ', $values) . "};\n";
                    $arguments_ []= "($ctype) p{$i}[i$i]";
                    $prints .= $this->printer($parameter) . "(($ctype) p{$i}[i$i]); ";
                }

                foreach ($parameters as $i => $parameter)
                {
                    $c .= $indent . "for (unsigned i$i = 0; i$i < sizeof(p$i) / sizeof(p{$i}[0]); i$i++)\n";
                    $indent .= '    ';
                }

                $c .= $indent . "{\n";
                $c .= $indent . "    printf(\"$name\"); $prints\n";
                $c .= $indent . '    printf(" ="); ' . $this->printer($return) . "($name(" . implode(', ', $arguments_) . ")); printf(\"\\n\");\n";
                $c .= $indent . "}\n";
            }

            $rows = $this->extra[$name] ?? [];

            if ($rows !== [])
            {
                // NB: As data and a loop, not a call each: tens of thousands of rows would make a C function the compiler takes minutes over
                $c .= '        static const struct { ' . implode(' ', array_map(fn(CType $t, int $i) => ($t->isFloat() ? 'double' : ($t->signed ? 'long long' : 'unsigned long long')) . " v$i;", $parameters, array_keys($parameters))) . " } rows[] = {\n";

                foreach ($rows as $row)
                    $c .= '            {' . implode(', ', array_map(fn($v, CType $t) => $this->literal($v, $this->pool($t)), $row, $parameters)) . "},\n";

                $c .= "        };\n        for (unsigned r = 0; r < sizeof(rows) / sizeof(rows[0]); r++)\n        {\n";

                $values = [];
                $prints = '';

                foreach ($parameters as $i => $parameter)
                {
                    $ctype = $this->ctype($parameter);
                    $values []= "($ctype) rows[r].v$i";
                    $prints .= $this->printer($parameter) . "(($ctype) rows[r].v$i); ";
                }

                $c .= "            printf(\"$name\"); $prints printf(\" =\"); " . $this->printer($return) . "($name(" . implode(', ', $values) . ")); printf(\"\\n\");\n        }\n";
            }

            $c .= "    }\n";
        }

        $c .= "    return 0;\n}\n";

        $dir = sys_get_temp_dir() . '/phpdoom-semantics-' . getmypid();
        @mkdir($dir);

        file_put_contents("$dir/driver.c", $c);

        $binary = "$dir/driver";
        $command = array_merge(
            [$this->clang, '--target=i386-linux-gnu', '-m32', '-fuse-ld=bfd', '-w', '-O0', '-fwrapv', '-fno-strict-aliasing', '-fno-common'],
            $arguments,
            ["$dir/driver.c"],
            $sources,
            ['-lm', '-o', $binary]
        );

        $this->execute($command, "compiling the driver (kept in $dir)");

        $output = $this->execute([$binary], 'running the driver');

        foreach (glob("$dir/*") ?: [] as $file)
            unlink($file);

        rmdir($dir);

        return explode("\n", rtrim($output, "\n"));
    }

    private function ctype(CType $type): string
    {
        if ($type->isFloat())
            return 'double';

        return match ($type->bits)
        {
            8 => $type->signed ? 'signed char' : 'unsigned char',
            16 => $type->signed ? 'short' : 'unsigned short',
            32 => $type->signed ? 'int' : 'unsigned',
            default => 'long long'
        };
    }

    private function printer(CType $type): string
    {
        return match (true)
        {
            $type->isFloat() => 'pd',
            $type->kind === TypeKind::Void => throw new TransformException('Void functions have nothing to print'),
            $type->signed => 'pi',
            default => 'pu'
        };
    }

    private function literal(int|float $value, string $pool): string
    {
        if (is_float($value))
            return var_export($value, true);

        if ($value === PHP_INT_MIN)
            return '(-9223372036854775807LL - 1)';

        return $value < 0 ? "($value" . 'LL)' : ($pool[0] === 'u' ? $value . 'ULL' : $value . 'LL');
    }

    /**
     * @param list<string> $command
     */
    private function execute(array $command, string $what): string
    {
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);

        if (!is_resource($process))
            throw new TransformException("Couldn't start $what");

        $output = stream_get_contents($pipes[1]);
        $errors = stream_get_contents($pipes[2]);

        if (proc_close($process) !== 0)
            throw new TransformException("Failed $what: $errors");

        return (string) $output;
    }

    // ---------------------------------------------------------------- the PHP side

    /**
     * @return list<string>
     */
    private function translated(): array
    {
        $lines = [];

        foreach ($this->signatures as $name => [$parameters, $return])
        {
            $function = "Doom\\$name";

            foreach ([...(in_array($name, $this->exclusive, true) ? [] : $this->combinations(...$parameters)), ...($this->extra[$name] ?? [])] as $arguments)
            {
                $line = $name;

                foreach ($arguments as $i => $argument)
                    $line .= ' ' . $this->format($argument, $parameters[$i]);

                if (!is_callable($function))
                    throw new TransformException("$function was not translated");

                $lines[] = $line . ' = ' . $this->format($function(...$arguments), $return);
            }
        }

        return $lines;
    }

    private function format(mixed $value, CType $type): string
    {
        if ($type->isFloat())
        {
            if (!is_float($value) && !is_int($value))
                throw new TransformException('A double function returned ' . get_debug_type($value));

            $value = (float) $value;

            return is_nan($value) ? 'nan' : bin2hex(pack('E', $value));
        }

        if (!is_int($value))
            throw new TransformException('An integer function returned ' . get_debug_type($value));

        return (string) $value;
    }
}
