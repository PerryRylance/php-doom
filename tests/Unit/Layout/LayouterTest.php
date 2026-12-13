<?php

namespace Tests\Unit\Layout;

use PerryRylance\PhpDoom\Exceptions\TransformException;
use PerryRylance\PhpDoom\Layout\ArrayType;
use PerryRylance\PhpDoom\Layout\FieldType;
use PerryRylance\PhpDoom\Layout\IntegerType;
use PerryRylance\PhpDoom\Layout\Layout;
use PerryRylance\PhpDoom\Layout\PointerType;
use PerryRylance\PhpDoom\Layout\RecordType;
use PerryRylance\PhpDoom\Layout\LayoutReport;
use PerryRylance\PhpDoom\Layout\Layouter;
use PerryRylance\PhpDoom\Reduce\Reducer;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Tests\TestCase;

class LayouterTest extends TestCase
{
    private const ROOT = 'tests/Fixtures/layout/';

    /** @var list<string> */
    private static array $directories = [];

    private static ?LayoutReport $report = null;

    private static ?string $index = null;

    public static function tearDownAfterClass(): void
    {
        foreach (self::$directories as $directory)
            self::remove($directory);

        self::$directories = [];
        self::$report = null;
        self::$index = null;
    }

    private static function remove(string $directory): void
    {
        if (!is_dir($directory))
            return;

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($directory, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );

        foreach ($iterator as $entry)
            if ($entry instanceof SplFileInfo)
                $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());

        rmdir($directory);
    }

    private static function temporaryDirectory(): string
    {
        $directory = sys_get_temp_dir() . '/phpdoom-layout-' . bin2hex(random_bytes(6));

        self::$directories []= $directory;

        return $directory;
    }

    private static function layouter(): Layouter
    {
        return new Layouter(['--target=i386-linux-gnu', '-w'], 'clang-18');
    }

    private function report(): LayoutReport
    {
        if (self::$report === null)
        {
            self::$index = self::temporaryDirectory();

            (new Reducer([self::ROOT]))->run(self::ROOT . '*.ast.json', self::$index);

            self::$report = self::layouter()->run(self::$index, self::temporaryDirectory());
        }

        return self::$report;
    }

    private function layout(string $type): Layout
    {
        foreach ($this->report()->layouts as $layout)
            if ($layout->type === $type || in_array($type, $layout->aliases, true))
                return $layout;

        $this->fail("No layout for $type. Have: " . implode(', ', array_map(fn(Layout $l) => $l->type, $this->report()->layouts)));
    }

    /**
     * @return array<string, int> field name => offset
     */
    private function offsets(Layout $layout): array
    {
        $offsets = [];

        foreach ($layout->fields as $field)
            $offsets[$field->name] = $field->offset;

        return $offsets;
    }

    public function testAnAnonymousStructIsReachedThroughItsTypedef(): void
    {
        $layout = $this->layout('padded_t');

        $this->assertSame(8, $layout->size);
        $this->assertSame(4, $layout->align);
        $this->assertSame(['c' => 0, 'i' => 4], $this->offsets($layout));
        $this->assertFalse($layout->isUnion);
    }

    public function testANamedStructIsReachedThroughItsTag(): void
    {
        $layout = $this->layout('struct tagged_s');

        $this->assertSame(12, $layout->size);
        $this->assertSame(['a' => 0, 'b' => 2, 'next' => 8], $this->offsets($layout));
    }

    public function testFieldSizesAreRecorded(): void
    {
        $sizes = [];

        foreach ($this->layout('struct tagged_s')->fields as $field)
            $sizes[$field->name] = $field->size;

        $this->assertSame(['a' => 2, 'b' => 3, 'next' => 4], $sizes);
    }

    public function testALongLongIsFourByteAlignedInAStructOnI386(): void
    {
        // NB: This is the point of asking clang rather than working it out. On x86-64 this would be 16, and
        // the same goes for a double, which Doom doesn't use (so it isn't supported, see TypeResolver)
        $layout = $this->layout('wide_t');

        $this->assertSame(12, $layout->size);
        $this->assertSame(4, $layout->align);
        $this->assertSame(['wide' => 0, 'c' => 8], $this->offsets($layout));
    }

    public function testAUnion(): void
    {
        $layout = $this->layout('union both_u');

        $this->assertTrue($layout->isUnion);
        $this->assertSame(8, $layout->size);
        $this->assertSame(['c' => 0, 'i' => 0], $this->offsets($layout));
    }

    public function testNestedRecordsHaveTheirOwnLayouts(): void
    {
        $outer = $this->layout('nested_t');

        $this->assertSame(52, $outer->size);
        $this->assertSame(
            ['kind' => 0, 'u' => 4, 'named' => 8, 'padded' => 12, 'array' => 20, 'which' => 44, 'callback' => 48],
            $this->offsets($outer)
        );

        $union = $this->layout('__typeof__(((nested_t *) 0)->u)');

        $this->assertTrue($union->isUnion);
        $this->assertSame(4, $union->size);
        $this->assertSame(['i' => 0, 'c' => 0], $this->offsets($union));

        $this->assertSame(4, $this->layout('struct inner_s')->size);
    }

    public function testARecordDefinedInACFileIsProbedThroughThatFile(): void
    {
        $layout = $this->layout('in_c_file_t');

        $this->assertSame(4, $layout->size);
        $this->assertSame(['tag' => 0, 'value' => 2], $this->offsets($layout));
    }

    private function typeOf(string $record, string $field): FieldType
    {
        foreach ($this->layout($record)->fields as $f)
            if ($f->name === $field)
                return $f->type;

        $this->fail("$record has no field $field");
    }

    public function testIntegerFieldsKnowTheirWidthAndSignedness(): void
    {
        $expected = [
            'sc' => [1, true], 'uc' => [1, false], 'c' => [1, true],
            's' => [2, true], 'us' => [2, false],
            'i' => [4, true], 'ui' => [4, false], 'l' => [4, true], 'ul' => [4, false],
            'wide' => [8, true],
        ];

        foreach ($expected as $field => [$width, $signed])
            $this->assertEquals(new IntegerType($width, $signed), $this->typeOf('mixed_t', $field), $field);
    }

    public function testAnEnumIsSignedOnlyIfClangMadeItSo(): void
    {
        // NB: Clang makes an enum unsigned unless an enumerator is negative. This is asked of clang, not assumed
        $this->assertEquals(new IntegerType(4, true), $this->typeOf('mixed_t', 'se'));
        $this->assertEquals(new IntegerType(4, false), $this->typeOf('mixed_t', 'ue'));
    }

    public function testTypedefsAreSeenThrough(): void
    {
        $this->assertEquals(new ArrayType(new IntegerType(1, false), 5), $this->typeOf('mixed_t', 'bytes'));
        $this->assertEquals(new ArrayType(new ArrayType(new IntegerType(4, true), 3), 2), $this->typeOf('mixed_t', 'grid'));
        $this->assertEquals(new ArrayType(new IntegerType(4, true), 3), $this->typeOf('mixed_t', 'vec'), 'a typedef of an array');
    }

    public function testPointersAndFunctionPointers(): void
    {
        foreach (['ptr', 'cb', 'raw_cb', 'str'] as $field)
            $this->assertEquals(new PointerType(), $this->typeOf('mixed_t', $field), $field);
    }

    public function testRecordsAreReferredToByTheIdOfTheirLayout(): void
    {
        $padded = $this->layout('padded_t');
        $nested = $this->layout('nested_t');
        $overlay = $this->layout('__typeof__(((struct mixed_s *) 0)->overlay)');

        $this->assertEquals(new ArrayType(new RecordType($padded->id), 2), $this->typeOf('mixed_t', 'pads'), 'through a typedef of a typedef');
        $this->assertEquals(new RecordType($nested->id), $this->typeOf('mixed_t', 'nested'));
        $this->assertEquals(new RecordType($overlay->id), $this->typeOf('mixed_t', 'overlay'));
        $this->assertSame(4, $overlay->size);
        $this->assertEquals(new ArrayType(new IntegerType(2, true), 2), $this->typeOf('__typeof__(((struct mixed_s *) 0)->overlay)', 'halves'));
    }

    public function testTypedefNamesAreRecordedAsAliases(): void
    {
        $this->assertContains('padded_t', $this->layout('padded_t')->aliases);
        $this->assertContains('padded_alias_t', $this->layout('padded_t')->aliases);
        $this->assertContains('nested_t', $this->layout('nested_t')->aliases);
        $this->assertContains('mixed_t', $this->layout('mixed_t')->aliases);
    }

    public function testEveryRecordFieldHasALayoutOfTheSizeThatWasProbed(): void
    {
        $layouts = $this->report()->layouts;

        foreach ($layouts as $layout)
            foreach ($layout->fields as $field)
            {
                $type = $field->type;
                $count = 1;

                while ($type instanceof ArrayType)
                {
                    $count *= $type->count;
                    $type = $type->element;
                }

                if ($type instanceof RecordType)
                    $this->assertSame($field->size, $count * $layouts[$type->id]->size, "$layout->type.$field->name");
            }
    }

    public function testTheJsonCarriesTypesAndAliases(): void
    {
        $this->report();

        $json = file_get_contents(self::$index . '/layouts.json');
        $this->assertIsString($json);

        $decoded = json_decode($json, true, 32, JSON_THROW_ON_ERROR);
        $this->assertIsArray($decoded);

        foreach ($decoded as $entry)
        {
            $this->assertIsArray($entry);

            if ($entry['type'] === 'padded_t')
            {
                $this->assertIsArray($entry['fields']);
                $this->assertIsArray($entry['fields'][0]);
                $this->assertSame(['kind' => 'int', 'width' => 1, 'signed' => true], $entry['fields'][0]['type']);
                $this->assertIsArray($entry['aliases']);
                $this->assertContains('padded_t', $entry['aliases']);
            }
        }
    }

    public function testAForwardDeclarationHasNoLayout(): void
    {
        foreach ($this->report()->layouts as $layout)
            $this->assertNotSame('struct forward_s', $layout->type);
    }

    public function testARecordInsideAFunctionCannotBeProbedAndIsSaidSo(): void
    {
        $this->assertCount(1, $this->report()->localRecords);
        $this->assertStringContainsString('function_with_local_record', $this->report()->localRecords[0]);
    }

    public function testEveryLayoutIsConsistent(): void
    {
        foreach ($this->report()->layouts as $layout)
        {
            $this->assertGreaterThan(0, $layout->size, $layout->type);
            $this->assertContains($layout->align, [1, 2, 4, 8], $layout->type);
            $this->assertSame(0, $layout->size % $layout->align, $layout->type);

            foreach ($layout->fields as $field)
                $this->assertLessThanOrEqual($layout->size, $field->offset + $field->size, "$layout->type.$field->name");
        }
    }

    public function testWritesLayoutsAndTheyAreTheSameEveryTime(): void
    {
        $this->report();

        $path = self::$index . '/layouts.json';
        $json = file_get_contents($path);

        $this->assertIsString($json);

        $decoded = json_decode($json, true, 16, JSON_THROW_ON_ERROR);
        $this->assertIsArray($decoded);
        $this->assertCount(count($this->report()->layouts), $decoded);

        self::layouter()->run((string) self::$index, self::temporaryDirectory());

        $this->assertSame($json, file_get_contents($path));
    }

    public function testAProbeThatDoesNotCompileIsAnErrorNotAGap(): void
    {
        $this->report();

        $layouter = new Layouter(['--target=i386-linux-gnu', '-w', '-DBROKEN'], 'clang-18');

        $directory = self::temporaryDirectory();
        $index = self::temporaryDirectory();

        mkdir($index);
        copy(self::$index . '/declarations.json', "$index/declarations.json");

        // NB: Corrupt a field name so that offsetof can't find it
        $declarations = file_get_contents("$index/declarations.json");
        $this->assertIsString($declarations);
        file_put_contents("$index/declarations.json", str_replace('"name":"callback"', '"name":"no_such_field"', $declarations));

        $this->expectException(TransformException::class);
        $this->expectExceptionMessageMatches('/no_such_field|no member/');

        $layouter->run($index, $directory);
    }

    public function testAMissingIndexIsAnError(): void
    {
        $this->expectException(TransformException::class);

        self::layouter()->run(sys_get_temp_dir() . '/phpdoom-nothing-here', self::temporaryDirectory());
    }
}
