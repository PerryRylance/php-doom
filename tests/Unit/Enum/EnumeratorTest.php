<?php

namespace Tests\Unit\Enum;

use InvalidArgumentException;
use PerryRylance\PhpDoom\Enum\Enumeration;
use PerryRylance\PhpDoom\Enum\Enumerator;
use PerryRylance\PhpDoom\Enum\Enumerations;
use PerryRylance\PhpDoom\Enum\EnumProber;
use PerryRylance\PhpDoom\Exceptions\TransformException;
use Tests\Unit\Struct\StructTestCase;

class EnumeratorTest extends StructTestCase
{
    private static ?Enumerations $enums = null;

    private function enums(): Enumerations
    {
        if (self::$enums !== null)
            return self::$enums;

        (new EnumProber(self::clangArguments(), 'clang-18'))->run(self::index(), self::probes('enums'));

        return self::$enums = Enumerations::load(self::index() . '/enums.json');
    }

    private function enum(string $name): Enumeration
    {
        foreach ($this->enums()->all() as $enum)
            if ($enum->name === $name)
                return $enum;

        $this->fail("No enum $name");
    }

    /**
     * @return array<string, int>
     */
    private function values(string $name): array
    {
        $values = [];

        foreach ($this->enum($name)->constants as $constant)
            $values[$constant->name] = $constant->value;

        return $values;
    }

    public function testImplicitValuesFollowExplicitOnesAsInC(): void
    {
        $this->assertSame([
            'C_FIRST' => 0, 'C_SECOND' => 1, 'C_EXPLICIT' => 10, 'C_AFTER' => 11, 'C_NEGATIVE' => -5, 'C_NEXT' => -4,
            'C_EXPRESSION' => 81, 'C_REFERS' => 101, 'C_BIG' => 0x7fffffff,
        ], $this->values('counting_e'));
    }

    public function testClangEvaluatesMacrosExpressionsAndOtherEnumerators(): void
    {
        $values = $this->values('counting_e');

        $this->assertSame(40 * 2 + 1, $values['C_EXPRESSION']);
        $this->assertSame($values['C_SECOND'] + 100, $values['C_REFERS']);
    }

    public function testAnEnumIsNamedByItsTagOrItsTypedef(): void
    {
        $this->assertSame(['M_ONE' => 1, 'M_TWO' => 2], $this->values('typedefed_enum_t'));
        $this->assertSame(['false_' => 0, 'true_' => 1, 'false' => 0, 'true' => 1], $this->values('boolish_t'));
    }

    public function testAnAnonymousEnumHasNoNameButItsConstantsAreThere(): void
    {
        $this->assertSame(3, $this->enums()->value('ANON_A'));
        $this->assertSame(4, $this->enums()->value('ANON_B'));
    }

    public function testAnEnumDefinedInACFileIsFoundToo(): void
    {
        $this->assertSame(100, $this->enums()->value('LOCAL_A'));
        $this->assertSame(101, $this->enums()->value('LOCAL_B'));
        $this->assertSame(202, $this->enums()->value('LOCAL_C'));
    }

    public function testEverythingHasAFile(): void
    {
        foreach ($this->enums()->all() as $enum)
            $this->assertMatchesRegularExpression('/\.(c|h)$/', $enum->file);

        $this->assertSame('tests/Fixtures/layout/layout.c', $this->enums()->fileOf('LOCAL_A'));
        $this->assertSame('tests/Fixtures/layout/types.h', $this->enums()->fileOf('C_FIRST'));
    }

    public function testAnUnknownConstantIsAnError(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/NO_SUCH/');

        $this->enums()->value('NO_SUCH_CONSTANT');
    }

    public function testTheSameNameInTwoEnumsIsAnErrorWhenFound(): void
    {
        $this->expectException(TransformException::class);
        $this->expectExceptionMessageMatches('/DUP/');

        new Enumerations([
            new Enumeration('a.h:1:EnumDecl:', 'a', 'a.h', [new Enumerator('DUP', 1)]),
            new Enumeration('b.c:1:EnumDecl:', 'b', 'b.c', [new Enumerator('DUP', 2)]),
        ]);
    }
}
