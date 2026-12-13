<?php

namespace Tests\Unit\Layout;

use PerryRylance\PhpDoom\Exceptions\TransformException;
use PerryRylance\PhpDoom\Layout\Layout;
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
            if ($layout->type === $type)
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

    public function testADoubleIsFourByteAlignedInAStructOnI386(): void
    {
        // NB: This is the point of asking clang rather than working it out. On x86-64 this would be 16
        $layout = $this->layout('double_t_');

        $this->assertSame(12, $layout->size);
        $this->assertSame(4, $layout->align);
        $this->assertSame(['d' => 0, 'c' => 8], $this->offsets($layout));

        $this->assertSame(12, $this->layout('wide_t')->size, 'long long is the same');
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
