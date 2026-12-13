<?php

namespace Tests\Unit\Globals;

use PerryRylance\PhpDoom\Elf\ElfObject;
use PerryRylance\PhpDoom\Elf\ObjectCompiler;
use PerryRylance\PhpDoom\Globals\GlobalMatch;
use PerryRylance\PhpDoom\Globals\GlobalMatcher;
use PerryRylance\PhpDoom\Index\Scope;
use PerryRylance\PhpDoom\Index\Shape;
use PerryRylance\PhpDoom\Index\Variable;
use Tests\TestCase;

class GlobalMatcherTest extends TestCase
{
    private const SOURCE = 'tests/Fixtures/objects/data.c';

    private static ?ElfObject $object = null;
    private static ?string $file = null;

    private static function object(): ElfObject
    {
        if (self::$object !== null)
            return self::$object;

        self::$file = sys_get_temp_dir() . '/phpdoom-match-' . bin2hex(random_bytes(4)) . '.o';

        (new ObjectCompiler(['--target=i386-linux-gnu'], 'clang-18'))->compile(self::SOURCE, self::$file);

        return self::$object = ElfObject::parse((string) file_get_contents(self::$file));
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$file !== null && is_file(self::$file))
            unlink(self::$file);

        self::$object = self::$file = null;
    }

    private function global(string $name, Shape $shape = Shape::Scalar): Variable
    {
        return new Variable($name, $name, Scope::Global, null, 'int', $shape, false, []);
    }

    private function fileStatic(string $name): Variable
    {
        return new Variable(self::SOURCE . "::$name", $name, Scope::FileStatic, null, 'int', Shape::Scalar, false, []);
    }

    private function staticLocal(string $function, string $name, int $offset): Variable
    {
        return new Variable(self::SOURCE . ":$offset:VarDecl:$name", $name, Scope::StaticLocal, $function, 'int', Shape::Scalar, false, []);
    }

    /**
     * @param list<Variable> $variables
     */
    private function match(array $variables): GlobalMatch
    {
        return (new GlobalMatcher())->match($variables, [self::SOURCE => self::object()]);
    }

    /**
     * @return list<Variable>
     */
    private function everything(): array
    {
        $globals = ['initialised', 'zeroed', 'shorts', 'name', 'table', 'pointer_into_table', 'greeting', 'entries', 'sgn', 'uns', 'bytes', 'fixeds', 'strings'];

        return [
            ...array_map(fn(string $n) => $this->global($n), $globals),
            $this->fileStatic('hidden'),
            $this->fileStatic('hidden_text'),
            $this->staticLocal('uses_static', 'counter', 100),
            $this->staticLocal('uses_static', 'buffer', 120),
            $this->staticLocal('uses_two', 'tick', 200),
            $this->staticLocal('uses_two', 'tick', 300),
            $this->staticLocal('uses_counter_too', 'counter', 400),
            // NB: Parameters and locals have no storage to match
            new Variable('local', 'x', Scope::Local, 'f', 'int', Shape::Scalar, false, []),
        ];
    }

    public function testEveryVariableFindsItsSymbol(): void
    {
        $match = $this->match($this->everything());

        $this->assertSame([], $match->unmatchedSymbols);
        $this->assertSame([], $match->undefined);
        $this->assertCount(20, $match->data);
        $this->assertSame(pack('V', 0x12345678), $match->data['initialised']->bytes());
    }

    public function testAFileStaticIsFoundByFileAndName(): void
    {
        $match = $this->match($this->everything());

        $this->assertSame(pack('V', 7), $match->data[self::SOURCE . '::hidden']->bytes());
        $this->assertFalse($match->data[self::SOURCE . '::hidden']->symbol->isGlobal);
    }

    public function testTwoStaticLocalsOfOneNameAreToldApartByTheOrderTheyWereDeclared(): void
    {
        $match = $this->match($this->everything());

        $this->assertSame(pack('V', 1), $match->data[self::SOURCE . ':200:VarDecl:tick']->bytes());
        $this->assertSame(pack('V', 2), $match->data[self::SOURCE . ':300:VarDecl:tick']->bytes());
    }

    public function testStaticLocalsOfTheSameNameInDifferentFunctionsAreNotConfused(): void
    {
        $match = $this->match($this->everything());

        $this->assertSame(pack('V', 9), $match->data[self::SOURCE . ':100:VarDecl:counter']->bytes());
        $this->assertSame(pack('V', 11), $match->data[self::SOURCE . ':400:VarDecl:counter']->bytes());
    }

    public function testASymbolNothingAccountsForIsReported(): void
    {
        $variables = array_values(array_filter($this->everything(), fn(Variable $v) => $v->name !== 'table'));

        $match = $this->match($variables);

        $this->assertSame([self::SOURCE . ': table'], $match->unmatchedSymbols);
    }

    public function testAVariableWithNoStorageIsReportedAsUndefinedNotAnError(): void
    {
        $match = $this->match([...$this->everything(), $this->global('declared_but_never_defined')]);

        $this->assertSame([], $match->unmatchedSymbols);
        $this->assertSame(['declared_but_never_defined'], array_map(fn(Variable $v) => $v->name, $match->undefined));
    }

    public function testAStaticLocalCountThatDisagreesIsReportedRatherThanGuessed(): void
    {
        $variables = array_values(array_filter($this->everything(), fn(Variable $v) => $v->key !== self::SOURCE . ':300:VarDecl:tick'));

        $match = $this->match($variables);

        $this->assertCount(2, array_filter($match->unmatchedSymbols, fn(string $s) => str_contains($s, 'uses_two.tick')));
        $this->assertArrayNotHasKey(self::SOURCE . ':200:VarDecl:tick', $match->data);
    }

    public function testAVariableRoundTripsThroughItsJson(): void
    {
        $variable = new Variable('k', 'n', Scope::StaticLocal, 'f', 'int[3]', Shape::ArrayOfScalars, true, ['why']);

        $this->assertEquals($variable, Variable::fromArray($variable->toArray()));
    }
}
