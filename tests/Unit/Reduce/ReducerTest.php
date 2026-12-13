<?php

namespace Tests\Unit\Reduce;

use PerryRylance\PhpDoom\Exceptions\TransformException;
use PerryRylance\PhpDoom\Reduce\Json;
use PerryRylance\PhpDoom\Reduce\Reducer;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use stdClass;
use Tests\TestCase;

class ReducerTest extends TestCase
{
    private const ASTS = 'tests/Fixtures/reduce/*.ast.json';

    /** @var list<string> */
    private array $directories = [];

    protected function tearDown(): void
    {
        foreach ($this->directories as $directory)
            $this->remove($directory);

        parent::tearDown();
    }

    private function temporaryDirectory(): string
    {
        $directory = sys_get_temp_dir() . '/phpdoom-reduce-' . bin2hex(random_bytes(6));

        $this->directories []= $directory;

        return $directory;
    }

    private function remove(string $directory): void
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

    /**
     * @return array<string, string> relative path => contents
     */
    private function snapshot(string $directory): array
    {
        $files = [];

        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, RecursiveDirectoryIterator::SKIP_DOTS));

        foreach ($iterator as $entry)
            if ($entry instanceof SplFileInfo && $entry->isFile())
                $files[substr($entry->getPathname(), strlen($directory) + 1)] = (string) file_get_contents($entry->getPathname());

        ksort($files);

        return $files;
    }

    private function reduce(string $directory): \PerryRylance\PhpDoom\Reduce\ReductionReport
    {
        return (new Reducer(['tests/Fixtures/reduce/']))->run(self::ASTS, $directory);
    }

    public function testWritesDeclarationsFunctionsAndInitialisers(): void
    {
        $directory = $this->temporaryDirectory();

        $report = $this->reduce($directory);

        $files = array_keys($this->snapshot($directory));

        $this->assertSame([
            'declarations.json',
            'functions/a/add.json',
            'functions/b/helper.json',
            'functions/b/use.json',
            'initialisers/a/counter.json',
            'initialisers/a/partial.json',
            'initialisers/a/table.json',
            'initialisers/a/var_one.json',
        ], $files);

        $this->assertSame(2, $report->translationUnits);
        $this->assertSame(3, $report->functions);
        $this->assertSame(4, $report->initialisers);
    }

    public function testADeclarationInAHeaderIsOnlyKeptOnce(): void
    {
        $directory = $this->temporaryDirectory();

        $report = $this->reduce($directory);

        $decoded = json_decode((string) file_get_contents("$directory/declarations.json"));
        $this->assertIsArray($decoded);
        $this->assertCount($report->declarations, $decoded);
        $this->assertLessThan($report->declarationsSeen, $report->declarations);

        $names = array_map(fn(mixed $node) => $node instanceof stdClass ? Json::optString($node, 'name') : null, $decoded);

        $this->assertSame(1, count(array_filter($names, fn(?string $name) => $name === 'fixed_t')));
        $this->assertSame(1, count(array_filter($names, fn(?string $name) => $name === 'point_t')));
    }

    public function testTheSameDeclarationIsIdenticalWhicheverTranslationUnitItWasSeenFrom(): void
    {
        $this->assertSame([], $this->reduce($this->temporaryDirectory())->variants);
    }

    public function testDeclarationsAreOrderedByFileAndOffset(): void
    {
        $directory = $this->temporaryDirectory();

        $this->reduce($directory);

        $decoded = json_decode((string) file_get_contents("$directory/declarations.json"));
        $this->assertIsArray($decoded);

        $keys = [];

        foreach ($decoded as $node)
        {
            $this->assertInstanceOf(stdClass::class, $node);

            $loc = Json::optObject($node, 'loc');
            $this->assertNotNull($loc);

            // NB: Ordered by where it is in the translation unit, so by the expansion for something a macro generated
            $loc = Json::optObject($loc, 'expansionLoc') ?? $loc;

            $keys []= [Json::string($loc, 'file'), Json::optInt($loc, 'offset')];
        }

        $sorted = $keys;
        sort($sorted);

        $this->assertSame($sorted, $keys);
    }

    public function testBodiesAndInitialisersAreNotInTheDeclarations(): void
    {
        $directory = $this->temporaryDirectory();

        $this->reduce($directory);

        $declarations = (string) file_get_contents("$directory/declarations.json");

        $this->assertStringNotContainsString('CompoundStmt', $declarations);
        $this->assertStringNotContainsString('InitListExpr', $declarations);

        $this->assertStringContainsString('CompoundStmt', (string) file_get_contents("$directory/functions/a/add.json"));
        $this->assertStringContainsString('InitListExpr', (string) file_get_contents("$directory/initialisers/a/table.json"));
    }

    public function testTheOutputIsTheSameEveryTime(): void
    {
        // NB: Clang's ids are heap addresses and change on every run. Ours must not
        $first = $this->temporaryDirectory();
        $second = $this->temporaryDirectory();

        $this->reduce($first);
        $this->reduce($second);

        $this->assertSame($this->snapshot($first), $this->snapshot($second));
    }

    public function testAnEarlierRunsJsonIsRemovedButOtherFilesAreNot(): void
    {
        $directory = $this->temporaryDirectory();

        mkdir("$directory/functions/gone", 0777, true);
        file_put_contents("$directory/functions/gone/old.json", '{}');
        file_put_contents("$directory/notes.txt", 'keep me');

        $this->reduce($directory);

        $this->assertFileDoesNotExist("$directory/functions/gone/old.json");
        $this->assertDirectoryDoesNotExist("$directory/functions/gone");
        $this->assertFileExists("$directory/notes.txt");
    }

    public function testNoAstsIsAnError(): void
    {
        $this->expectException(TransformException::class);

        (new Reducer(['x/']))->run('tests/Fixtures/reduce/nothing-*.json', $this->temporaryDirectory());
    }
}
