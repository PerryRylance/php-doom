<?php

namespace Tests\Unit\Translate;

use PerryRylance\PhpDoom\Exceptions\TransformException;
use Tests\TestCase;

/**
 * The translator's arithmetic, conversions and control flow against the compiler's: each function in
 * tests/Fixtures/semantics/semantics.c is compiled for i386 and run natively, and translated and run in PHP, over the same inputs.
 * Any difference is a translator bug (or a place where C and PHP can't agree, which needs a decision).
 */
class SemanticsTest extends TestCase
{
    /** @var array{list<string>, list<string>}|null */
    private static ?array $results = null;

    /** @var list<string> */
    private static array $names = [];

    /**
     * @return array{list<string>, list<string>}
     */
    private static function results(): array
    {
        if (self::$results !== null)
            return self::$results;

        $path = __DIR__ . '/../../Fixtures/semantics/semantics.c';
        $clang = getenv('CLANG') ?: 'clang';

        $process = proc_open([$clang, '--target=i386-linux-gnu', '-w', '-Xclang', '-ast-dump=json', '-fsyntax-only', $path], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);

        if (!is_resource($process))
            throw new TransformException("Couldn't run $clang");

        $json = stream_get_contents($pipes[1]);
        stream_get_contents($pipes[2]);
        proc_close($process);

        /** @var array<string, mixed> $ast */
        $ast = json_decode((string) $json, true, 512, JSON_THROW_ON_ERROR);

        $functions = [];

        foreach (is_array($ast['inner'] ?? null) ? $ast['inner'] : [] as $node)
        {
            if (!is_array($node) || ($node['kind'] ?? null) !== 'FunctionDecl' || !is_array($node['inner'] ?? null))
                continue;

            $hasBody = false;

            foreach ($node['inner'] as $child)
                if (is_array($child) && ($child['kind'] ?? null) === 'CompoundStmt')
                    $hasBody = true;

            if ($hasBody)
            {
                /** @var array<string, mixed> $node */
                $functions []= $node;
            }
        }

        $environment = new FixtureEnvironment($ast);

        $setup = <<<'PHP'
            $GLOBALS['g_i'] = 0; $GLOBALS['g_u'] = 0; $GLOBALS['g_s'] = 0; $GLOBALS['g_uc'] = 0; $GLOBALS['g_d'] = 0.0;
            $GLOBALS['g_arr'] = array_fill(0, 8, 0); $GLOBALS['g_bytes'] = array_fill(0, 4, 0);
            PHP;

        $differential = new Differential($environment, $clang);

        // NB: The setup is run after the functions are defined and before any is called, so the globals start as C's do: zero
        self::$results = $differential->run($functions, '#include "' . realpath($path) . '"', [], [], null, $setup);

        foreach ($functions as $function)
            self::$names[] = is_string($function['name'] ?? null) ? $function['name'] : '';

        return self::$results;
    }

    /**
     * @return array<string, array{string}>
     */
    public static function functions(): array
    {
        self::results();

        $cases = [];

        foreach (self::$names as $name)
            $cases[$name] = [$name];

        return $cases;
    }

    /**
     * @dataProvider functions
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('functions')]
    public function testItDoesWhatTheCompiledCodeDoes(string $name): void
    {
        [$native, $php] = self::results();

        $expected = array_values(array_filter($native, fn(string $line) => str_starts_with($line, "$name ")));
        $actual = array_values(array_filter($php, fn(string $line) => str_starts_with($line, "$name ")));

        $this->assertNotSame([], $expected, "$name was not run natively");
        $this->assertSameSize($expected, $actual, "$name was run a different number of times");

        foreach ($expected as $i => $line)
            $this->assertSame($line, $actual[$i], "$name: native on the left, PHP on the right");
    }
}
