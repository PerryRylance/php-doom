<?php

namespace Tests\Unit\Translate;

use PerryRylance\PhpDoom\Exceptions\TransformException;
use PerryRylance\PhpDoom\Translate\CType;
use PerryRylance\PhpDoom\Translate\TypeContext;
use PerryRylance\PhpDoom\Translate\TypeKind;
use Tests\TestCase;

class CTypeTest extends TestCase
{
    private function context(): TypeContext
    {
        return new TypeContext(['weapontype_t' => false, 'signedenum' => true], ['fixed_t' => 'int', 'byte' => 'unsigned char', 'boolean' => 'boolean', 'angle_t' => 'unsigned int', 'mobj_t' => 'mobj_t'], ['mobj_t']);
    }

    /**
     * @return array<string, array{string, int, bool}>
     */
    public static function integers(): array
    {
        return [
            'char is signed on i386' => ['char', 8, true],
            'unsigned char' => ['unsigned char', 8, false],
            'short' => ['short', 16, true],
            'unsigned short' => ['unsigned short', 16, false],
            'int' => ['int', 32, true],
            'unsigned' => ['unsigned', 32, false],
            'long is 32 bits' => ['long', 32, true],
            'unsigned long' => ['unsigned long', 32, false],
            'long long' => ['long long', 64, true],
            'const is ignored' => ['const unsigned char', 8, false],
            'a typedef' => ['fixed_t', 32, true],
            'a typedef of a typedef' => ['byte', 8, false],
            'an unsigned typedef' => ['angle_t', 32, false],
            'an enum is unsigned' => ['enum weapontype_t', 32, false],
            'unless a value is negative' => ['enum signedenum', 32, true],
            'a typedef of an anonymous enum' => ['boolean', 32, false],
        ];
    }

    /**
     * @dataProvider integers
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('integers')]
    public function testIntegers(string $spelled, int $bits, bool $signed): void
    {
        $type = CType::parse($spelled, $this->context());

        $this->assertSame(TypeKind::Int, $type->kind);
        $this->assertSame($bits, $type->bits);
        $this->assertSame($signed, $type->signed);
    }

    public function testRangesAreThoseOfTheType(): void
    {
        $this->assertSame([-128, 127], [CType::int(8, true)->min(), CType::int(8, true)->max()]);
        $this->assertSame([0, 65535], [CType::int(16, false)->min(), CType::int(16, false)->max()]);
        $this->assertSame([-2147483648, 2147483647], [CType::int(32, true)->min(), CType::int(32, true)->max()]);
        $this->assertSame([0, 4294967295], [CType::int(32, false)->min(), CType::int(32, false)->max()]);
        $this->assertSame([PHP_INT_MIN, PHP_INT_MAX], [CType::int(64, true)->min(), CType::int(64, true)->max()]);
    }

    public function testPointersAreAddresses(): void
    {
        foreach (['char *', 'const char *', 'mobj_t *', 'int (*)(int)'] as $spelled)
            $this->assertSame(TypeKind::Pointer, CType::parse($spelled, $this->context())->kind, $spelled);

        // NB: A pointer to a function is a pointer to something that is a function, and three of them are an array
        $function = CType::parse('int (*)(int)', $this->context());
        $this->assertSame(TypeKind::Function, $function->element?->kind);

        $table = CType::parse('void (*[3])()', $this->context());
        $this->assertSame([TypeKind::Array, 3, TypeKind::Pointer], [$table->kind, $table->count, $table->element?->kind]);

        $this->assertSame([0, 4294967295], [CType::pointer()->min(), CType::pointer()->max()]);
    }

    public function testArraysFunctionsAndRecords(): void
    {
        $array = CType::parse('unsigned char[256]', $this->context());

        $this->assertSame(TypeKind::Array, $array->kind);
        $this->assertSame(256, $array->count);
        $this->assertSame(8, $array->element?->bits);

        $this->assertSame(TypeKind::Function, CType::parse('fixed_t (fixed_t, fixed_t)', $this->context())->kind);
        $this->assertSame(TypeKind::Record, CType::parse('struct foo', $this->context())->kind);
        $this->assertSame(TypeKind::Record, CType::parse('mobj_t', $this->context())->kind, 'a typedef of an anonymous struct');
        $this->assertSame(TypeKind::Void, CType::parse('void', $this->context())->kind);
        $this->assertSame(TypeKind::Float, CType::parse('double', $this->context())->kind);
    }

    public function testAnEnumWithParenthesesInItsDescriptionIsNotAFunction(): void
    {
        $this->assertSame(TypeKind::Int, CType::parse('boolean', $this->context())->kind);
        $this->assertSame(TypeKind::Record, CType::parse('struct (unnamed struct at foo.c:3:1)', $this->context())->kind);
    }

    public function testADescriptionOfAnAnonymousTypeFallsBackToTheTypedefName(): void
    {
        $type = CType::fromNode(['qualType' => 'boolean', 'desugaredQualType' => 'enum (unnamed enum at doomtype.h:34:9)'], $this->context());

        $this->assertSame(TypeKind::Int, $type->kind);
        $this->assertFalse($type->signed);
    }

    public function testTheDesugaredTypeIsUsedWhenThereIsOne(): void
    {
        $type = CType::fromNode(['qualType' => 'fixed_t', 'desugaredQualType' => 'int'], $this->context());

        $this->assertSame(32, $type->bits);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function unsupported(): array
    {
        return ['float' => ['float'], 'long double' => ['long double'], 'a name nothing declares' => ['FILE_t']];
    }

    /**
     * @dataProvider unsupported
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('unsupported')]
    public function testWhatItDoesNotKnowIsAnErrorThatSaysSo(string $spelled): void
    {
        $this->expectException(TransformException::class);
        $this->expectExceptionMessageMatches('/' . preg_quote($spelled, '/') . '/');

        CType::parse($spelled, $this->context());
    }

    public function testAnUnsigned64BitIntegerCannotBeHeld(): void
    {
        $this->expectException(TransformException::class);

        CType::parse('unsigned long long', $this->context());
    }

    public function testTypedefsThatGoRoundInACircleAreAnError(): void
    {
        $this->expectException(TransformException::class);

        CType::parse('a', new TypeContext([], ['a' => 'b', 'b' => 'a']));
    }
}
