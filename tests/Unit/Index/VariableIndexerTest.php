<?php

namespace Tests\Unit\Index;

use PerryRylance\PhpDoom\Exceptions\TransformException;
use PerryRylance\PhpDoom\Index\IndexReport;
use PerryRylance\PhpDoom\Index\Scope;
use PerryRylance\PhpDoom\Index\Shape;
use PerryRylance\PhpDoom\Index\Variable;
use PerryRylance\PhpDoom\Index\VariableIndexer;
use PerryRylance\PhpDoom\Reduce\Reducer;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Tests\TestCase;

class VariableIndexerTest extends TestCase
{
    private const ROOT = 'tests/Fixtures/index/';

    /** @var list<string> */
    private static array $directories = [];

    private static ?IndexReport $report = null;

    public static function tearDownAfterClass(): void
    {
        foreach (self::$directories as $directory)
            self::remove($directory);

        self::$directories = [];
        self::$report = null;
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

    private static function reduced(): string
    {
        $directory = sys_get_temp_dir() . '/phpdoom-index-' . bin2hex(random_bytes(6));

        self::$directories []= $directory;

        (new Reducer([self::ROOT]))->run(self::ROOT . '*.ast.json', $directory);

        return $directory;
    }

    private function report(): IndexReport
    {
        return self::$report ??= (new VariableIndexer())->run(self::reduced());
    }

    /**
     * @return list<Variable>
     */
    private function all(string $name, ?Scope $scope = null): array
    {
        return array_values(array_filter(
            $this->report()->variables,
            fn(Variable $v) => $v->name === $name && ($scope === null || $v->scope === $scope)
        ));
    }

    private function one(string $name, ?Scope $scope = null): Variable
    {
        $found = $this->all($name, $scope);

        $this->assertCount(1, $found, "Expected one variable called $name");

        return $found[0];
    }

    /**
     * @param list<string> $names
     */
    private function assertTier(int $tier, array $names): void
    {
        foreach ($names as $name)
            $this->assertSame($tier, $this->one($name)->tier(), "$name should be tier $tier");
    }

    public function testScalarsWhoseAddressIsNeverTakenAreTier1(): void
    {
        $this->assertTier(1, [
            'scalar_plain', 'struct_ptr', 'typedef_ptr', 'shared_scalar', 'mode', 'ptr', 'handler', 'points_into', 'points_at',
            'local_scalar', 'param', 'out', 'array_param', 'static_scalar', 'i'
        ]);
    }

    public function testAScalarWhoseAddressIsTakenIsTier3(): void
    {
        $this->assertTier(3, ['scalar_addr', 'local_addr']);
    }

    public function testArraysAndStructsOnlyEverIndexedOrMemberAccessedAreTier2(): void
    {
        $this->assertTier(2, [
            'arr_pure', 'arr_sizeof', 'arr2d', 'rec_pure', 'rec_copy_target', 'rec_alias_pure', 'recs_pure',
            'node_pure', 'handlers', 'file_static_pure', 'with_init', 'local_pure', 'local_rec'
        ]);
    }

    public function testAnArrayOrStructThatEscapesIsTier3(): void
    {
        $this->assertTier(3, [
            'arr_decay', 'arr_addr', 'arr_passed', 'rec_addr', 'recs_addr', 'node_inner_addr',
            'node_inner_passed', 'local_passed', 'static_arr_passed', 'shared_arr'
        ]);
    }

    public function testEachWayOfEscapingIsGivenAsAReason(): void
    {
        $this->assertStringContainsString('address', $this->one('arr_addr')->reasons[0]);
        $this->assertStringContainsString('pointer', $this->one('arr_passed')->reasons[0]);
        $this->assertStringContainsString('sum', $this->one('arr_passed')->reasons[0]);
        $this->assertSame([], $this->one('arr_pure')->reasons);
    }

    public function testSizeofIsNotAnEscape(): void
    {
        $this->assertSame(2, $this->one('arr_sizeof')->tier());
    }

    public function testAnEscapeInAnInitialiserCounts(): void
    {
        $this->assertSame(3, $this->one('arr_decay')->tier());
        $this->assertStringContainsString('points_into', implode(' ', $this->one('arr_decay')->reasons));
    }

    public function testShapeIsWorkedOutThroughTypedefsAndPointers(): void
    {
        $this->assertSame(Shape::Scalar, $this->one('ptr')->shape);
        $this->assertSame(Shape::Scalar, $this->one('struct_ptr')->shape, 'a pointer to a struct is a scalar');
        $this->assertSame(Shape::ArrayOfScalars, $this->one('struct_ptrs')->shape, 'an array of pointers to structs');
        $this->assertSame(Shape::Scalar, $this->one('typedef_ptr')->shape);
        $this->assertSame(Shape::Scalar, $this->one('row_ptr')->shape, 'a pointer to an array');
        $this->assertSame(Shape::Scalar, $this->one('handler')->shape, 'a function pointer is a scalar');
        $this->assertSame(Shape::Scalar, $this->one('array_param')->shape, 'an array parameter is a pointer');
        $this->assertSame(Shape::Scalar, $this->one('mode')->shape);
        $this->assertSame(Shape::ArrayOfScalars, $this->one('arr2d')->shape);
        $this->assertSame(Shape::ArrayOfScalars, $this->one('handlers')->shape);
        $this->assertSame(Shape::Record, $this->one('rec_pure')->shape);
        $this->assertSame(Shape::Record, $this->one('rec_alias_pure')->shape, 'a typedef of a typedef of a struct');
        $this->assertSame(Shape::Record, $this->one('node_pure')->shape);
        $this->assertSame(Shape::ArrayOfRecords, $this->one('recs_pure')->shape);
    }

    public function testADeclarationInAHeaderAndItsDefinitionAreOneVariable(): void
    {
        $this->assertCount(1, $this->all('shared_arr'));
        $this->assertSame(Scope::Global, $this->one('shared_arr')->scope);
    }

    public function testAnEscapeInAnotherTranslationUnitCountsEverywhere(): void
    {
        // NB: Only other.c passes shared_arr to a function
        $this->assertSame(3, $this->one('shared_arr')->tier());
        $this->assertStringContainsString('other', $this->one('shared_arr')->reasons[0]);
    }

    public function testStaticsInDifferentFilesAreDifferentVariables(): void
    {
        $hidden = $this->all('hidden');

        $this->assertCount(2, $hidden);

        $tiers = array_map(fn(Variable $v) => $v->tier(), $hidden);
        sort($tiers);

        $this->assertSame([2, 3], $tiers);

        foreach ($hidden as $variable)
            $this->assertSame(Scope::FileStatic, $variable->scope);
    }

    public function testScopes(): void
    {
        $this->assertSame(Scope::Global, $this->one('scalar_plain')->scope);
        $this->assertSame(Scope::FileStatic, $this->one('file_static_pure')->scope);
        $this->assertSame(Scope::StaticLocal, $this->one('static_scalar')->scope);
        $this->assertSame(Scope::Local, $this->one('local_scalar')->scope);
        $this->assertSame(Scope::Parameter, $this->one('param')->scope);

        $this->assertSame('sum', $this->one('local_scalar')->function);
        $this->assertNull($this->one('scalar_plain')->function);
    }

    public function testAParameterWithoutANameIsLeftOut(): void
    {
        // NB: `static void unnamed(int)` has one, and nothing can refer to it
        $this->assertSame([], $this->all(''));
    }

    public function testOnlyTheProjectsVariablesAreIndexed(): void
    {
        $this->assertSame([], $this->all('stdin'));
    }

    public function testAVariableIsNotLostBecauseItWasOnlyDeclaredInAHeader(): void
    {
        // NB: 'mode' has an extern declaration in the header and a definition in the C file
        $this->assertCount(1, $this->all('mode'));
    }

    public function testWritesTheIndexAndItIsTheSameEveryTime(): void
    {
        $directory = self::reduced();

        $first = (new VariableIndexer())->run($directory);
        $json = file_get_contents($directory . '/variables.json');

        $this->assertIsString($json);
        $decoded = json_decode($json, true, 16, JSON_THROW_ON_ERROR);
        $this->assertIsArray($decoded);
        $this->assertCount(count($first->variables), $decoded);

        (new VariableIndexer())->run($directory);

        $this->assertSame($json, file_get_contents($directory . '/variables.json'));
    }

    public function testTheReportCountsVariablesByTier(): void
    {
        $report = $this->report();

        $this->assertSame(count($report->variables), array_sum($report->tiers));
        $this->assertGreaterThan(0, $report->tiers[1]);
        $this->assertGreaterThan(0, $report->tiers[2]);
        $this->assertGreaterThan(0, $report->tiers[3]);
    }

    public function testAMissingIndexIsAnError(): void
    {
        $this->expectException(TransformException::class);

        (new VariableIndexer())->run(sys_get_temp_dir() . '/phpdoom-does-not-exist');
    }
}
