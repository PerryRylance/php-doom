<?php

namespace Tests\Unit\Translate;

use Doom\Stack;
use PerryRylance\PhpDoom\Exceptions\TransformException;
use PerryRylance\PhpDoom\Layout\ArrayType;
use PerryRylance\PhpDoom\Layout\IntegerType;
use PerryRylance\PhpDoom\Layout\Layout;
use PerryRylance\PhpDoom\Layout\LayoutField;
use PerryRylance\PhpDoom\Layout\Layouts;
use PerryRylance\PhpDoom\Layout\PointerType;
use PerryRylance\PhpDoom\Layout\RecordType;
use PerryRylance\PhpDoom\Memory\Layout as MemoryLayout;
use PerryRylance\PhpDoom\Memory\Memory;
use Tests\TestCase;

/**
 * Pointers, structs and memory: each function in tests/Fixtures/semantics/memory.c is compiled for i386 and run natively, and
 * translated and run in PHP over emulated memory, over the same inputs, and what they print is compared.
 *
 * The layouts of the fixture's structs are written out here, and the fixture checks them against the compiler with
 * `_Static_assert`s, so a wrong one is a compile error rather than a quiet difference.
 */
class MemorySemanticsTest extends TestCase
{
    /** @var array{list<string>, list<string>}|null */
    private static ?array $results = null;

    /** @var list<string> */
    private static array $names = [];

    private static int $stackTop = 0;

    private static function layouts(): Layouts
    {
        $int = fn(int $width, bool $signed) => new IntegerType($width, $signed);

        return new Layouts([
            new Layout('rec', 'rec_t', false, 16, 4, [
                new LayoutField('a', 0, 1, $int(1, true)),
                new LayoutField('b', 1, 1, $int(1, false)),
                new LayoutField('c', 2, 2, $int(2, true)),
                new LayoutField('d', 4, 2, $int(2, false)),
                new LayoutField('e', 8, 4, $int(4, true)),
                new LayoutField('f', 12, 4, $int(4, false))
            ], ['rec_t']),
            new Layout('node', 'struct node', false, 12, 4, [
                new LayoutField('value', 0, 4, $int(4, true)),
                new LayoutField('next', 4, 4, new PointerType()),
                new LayoutField('tag', 8, 2, $int(2, true)),
                new LayoutField('flag', 10, 1, $int(1, false))
            ]),
            new Layout('ops', 'ops_t', false, 8, 4, [
                new LayoutField('op', 0, 4, new PointerType()),
                new LayoutField('arg', 4, 4, $int(4, true))
            ], ['ops_t']),
            new Layout('box', 'box_t', false, 52, 4, [
                new LayoutField('items', 0, 48, new ArrayType(new RecordType('rec'), 3)),
                new LayoutField('count', 48, 4, $int(4, true))
            ], ['box_t'])
        ]);
    }

    /**
     * @return array{list<string>, list<string>}
     */
    private static function results(): array
    {
        if (self::$results !== null)
            return self::$results;

        $path = (string) realpath(__DIR__ . '/../../Fixtures/semantics/memory.c');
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

            foreach ($node['inner'] as $child)
                if (is_array($child) && ($child['kind'] ?? null) === 'CompoundStmt')
                {
                    /** @var array<string, mixed> $node */
                    $functions []= $node;

                    break;
                }
        }

        $environment = new FixtureEnvironment($ast, ['rec_t' => 'rec_t', 'box_t' => 'box_t', 'ops_t' => 'ops_t'], self::layouts(), ['rec_t', 'box_t', 'ops_t']);

        $hidden = [];

        foreach ($functions as $function)
        {
            $name = is_string($function['name'] ?? null) ? $function['name'] : '';

            if (str_starts_with($name, 'h_'))
                $hidden []= $name;
            else
                self::$names[] = $name;
        }

        // NB: Run when the functions are defined and before any is called, so memory starts as it does natively: zero
        $setup = function () use ($environment): void
        {
            $layout = MemoryLayout::forData($environment->dataEnd());
            $memory = new Memory($layout->size);

            foreach ($environment->literals() as $address => $bytes)
                $memory->writeBytes($address, $bytes . "\0");

            self::$stackTop = $layout->stackTop;
            Stack::$sp = $layout->stackTop;
            $GLOBALS['g_plain'] = 0;
            $GLOBALS['g_op'] = 0;
            $GLOBALS['g_proc'] = 0;
            $GLOBALS['g_sink'] = 0;
            $GLOBALS['g_table_ops'] = array_fill(0, 3, 0);

            // NB: A struct held as a plain array is nested arrays, as the globals stage writes one
            $zero = ['a' => 0, 'b' => 0, 'c' => 0, 'd' => 0, 'e' => 0, 'f' => 0];
            $GLOBALS['g_plain_rec'] = $zero;
            $GLOBALS['g_plain_recs'] = [$zero, $zero];
            $GLOBALS['g_table'] = array_fill(0, 8, 0);

            // NB: The memory has to outlive this closure, and `$M` is a reference to its words
            $GLOBALS['memory'] = $memory;
        };

        $differential = new Differential($environment, $clang);

        return self::$results = $differential->run($functions, '#include "' . $path . '"', [], [], null, $setup, [], [], $hidden);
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

    public function testTheFrameIsGivenBackAfterEveryCall(): void
    {
        self::results();

        $this->assertSame(self::$stackTop, Stack::$sp, 'the stack pointer is where it started');
    }
}
