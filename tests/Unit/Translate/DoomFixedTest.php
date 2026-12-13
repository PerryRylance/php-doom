<?php

namespace Tests\Unit\Translate;

use PerryRylance\PhpDoom\Exceptions\TransformException;
use PerryRylance\PhpDoom\Translate\Binding;
use PerryRylance\PhpDoom\Translate\Environment;
use PerryRylance\PhpDoom\Translate\TypeContext;
use Tests\TestCase;

/**
 * Doom's own m_fixed.c: translated from its real AST, and run against the original compiled for i386.
 *
 * FixedDiv is the interesting one. It does its division in `double`, and on i386 the compiler evaluates that in the x87's
 * 80-bit registers, where PHP uses 64-bit doubles. So this feeds it, besides ordinary values, quotients that sit within a hair of a whole
 * number, which is where the two could differ.
 */
class DoomFixedTest extends TestCase
{
    /** @var array{list<string>, list<string>}|null */
    private static ?array $results = null;

    /**
     * @return array{list<string>, list<string>}
     */
    private static function results(): array
    {
        if (self::$results !== null)
            return self::$results;

        $root = dirname(__DIR__, 3);
        $path = "$root/build/ast/m_fixed.ast.json";

        if (!is_file($path))
            self::markTestSkipped("There is no $path: the ASTs are generated when the image is built (scripts/generate-asts.sh)");

        /** @var array<string, mixed> $ast */
        $ast = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);

        $functions = [];

        foreach (is_array($ast['inner'] ?? null) ? $ast['inner'] : [] as $node)
            if (is_array($node) && ($node['kind'] ?? null) === 'FunctionDecl' && in_array($node['name'] ?? null, ['FixedMul', 'FixedDiv', 'FixedDiv2'], true) && self::hasBody($node))
            {
                /** @var array<string, mixed> $node */
                $functions []= $node;
            }

        unset($ast);

        mt_srand(1993);

        $extra = ['FixedDiv' => [], 'FixedMul' => [], 'FixedDiv2' => []];

        for ($i = 0; $i < 60000; $i++)
        {
            // NB: Not INT_MIN: abs of it is itself, which sends FixedDiv to FixedDiv2 with a quotient too big, where the game stops with I_Error
            $a = mt_rand(-0x7FFFFFFF, 0x7FFFFFFF);
            $b = mt_rand(1, 0x7FFFFFFF) * (mt_rand(0, 1) ? 1 : -1);

            $extra['FixedMul'] []= [$a, $b];
            $extra['FixedDiv'] []= [$a, $b];

            // NB: a/b*65536 just above and just below a whole number: a = ceil(k*b/65536) and the one before it
            $k = mt_rand(1, 0x3FFFFFFF);
            $near = intdiv($k * abs($b), 65536) + 1;
            $sign = $b < 0 ? -1 : 1;

            foreach ([$near, $near - 1] as $candidate)
                if ($candidate > 0 && $candidate <= 0x7FFFFFFF)
                {
                    $extra['FixedDiv'] []= [$candidate * $sign * ($b < 0 ? -1 : 1) * 1, $b];
                    $extra['FixedDiv'] []= [-$candidate, $b];
                }
        }

        // NB: The hardest cases: a * 65536 = m * b + 1 or - 1, so a / b * 65536 is as close to a whole number as a quotient can be without being one
        for ($i = 0; $i < 30000; $i++)
        {
            $b = mt_rand(3, 0x7FFFFFFF) | 1;
            $inverse = self::inverse(65536 % $b, $b);

            foreach ([$inverse, $b - $inverse] as $a)
                if ($a > 0 && $a <= 0x7FFFFFFF)
                {
                    $extra['FixedDiv'] []= [$a, $b];
                    $extra['FixedDiv'] []= [-$a, $b];
                    $extra['FixedDiv'] []= [$a, -$b];
                }
        }

        $environment = new class implements Environment {
            public function types(): TypeContext
            {
                return new TypeContext([], ['fixed_t' => 'int']);
            }

            public function variable(array $declaration): Binding
            {
                throw new TransformException('m_fixed has no variables');
            }

            public function localInMemory(string $id): bool
            {
                return false;
            }

            public function enumerator(string $name): ?int
            {
                return null;
            }

            public function functionName(array $declaration): string
            {
                $name = $declaration['name'] ?? null;

                return is_string($name) ? $name : throw new TransformException('A function with no name');
            }

            public function string(string $bytes): int
            {
                return 4096;
            }

            public function functionIndex(array $declaration): int
            {
                throw new TransformException('This environment has no function pointers');
            }

            public function sizes(): \PerryRylance\PhpDoom\Translate\Sizes
            {
                return new \PerryRylance\PhpDoom\Translate\Sizes(new \PerryRylance\PhpDoom\Layout\Layouts([]));
            }
        };

        $source = $root . '/external/doom/linuxdoom-1.10/m_fixed.c';

        // NB: FixedDiv2 is only called by FixedDiv in the game, with the quotient checked, so it is compared through FixedDiv
        $differential = new Differential($environment, getenv('CLANG') ?: 'clang');

        // NB: The functions are translated together (FixedDiv calls FixedDiv2), so FixedDiv2 is translated but not driven
        return self::$results = $differential->run(
            $functions,
            "int FixedMul(int, int); int FixedDiv(int, int);\nvoid I_Error(char *e, ...) { __builtin_trap(); }",
            [$source],
            ["-I$root/external/doom/linuxdoom-1.10", '-DNORMALUNIX', '-DLINUX'],
            null,
            '',
            $extra,
            ['FixedMul', 'FixedDiv'],
            ['FixedDiv2']
        );
    }

    /**
     * The x with x * a = 1 (mod m), for odd m, by the extended Euclidean algorithm.
     */
    private static function inverse(int $a, int $m): int
    {
        [$r0, $r1] = [$m, $a];
        [$t0, $t1] = [0, 1];

        while ($r1 !== 0)
        {
            $q = intdiv($r0, $r1);
            [$r0, $r1] = [$r1, $r0 - $q * $r1];
            [$t0, $t1] = [$t1, $t0 - $q * $t1];
        }

        return $r0 === 1 ? (($t0 % $m) + $m) % $m : 0;
    }

    /**
     * @param array<mixed> $node
     */
    private static function hasBody(array $node): bool
    {
        foreach (is_array($node['inner'] ?? null) ? $node['inner'] : [] as $child)
            if (is_array($child) && ($child['kind'] ?? null) === 'CompoundStmt')
                return true;

        return false;
    }

    public function testFixedMulMatchesTheOriginal(): void
    {
        $this->assertSameResults('FixedMul');
    }

    public function testFixedDivMatchesTheOriginal(): void
    {
        $this->assertSameResults('FixedDiv');
    }

    private function assertSameResults(string $name): void
    {
        [$native, $php] = self::results();

        $expected = array_values(array_filter($native, fn(string $line) => str_starts_with($line, "$name ")));
        $actual = array_values(array_filter($php, fn(string $line) => str_starts_with($line, "$name ")));

        $this->assertNotSame([], $expected);
        $this->assertSameSize($expected, $actual);

        $differences = [];

        foreach ($expected as $i => $line)
            if ($line !== $actual[$i] && count($differences) < 5)
                $differences []= "native: $line   php: {$actual[$i]}";

        $this->assertSame([], $differences, count($expected) . " calls of $name");
    }
}
