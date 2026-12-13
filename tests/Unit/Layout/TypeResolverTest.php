<?php

namespace Tests\Unit\Layout;

use PerryRylance\PhpDoom\Exceptions\TransformException;
use PerryRylance\PhpDoom\Layout\SpelledKind;
use PerryRylance\PhpDoom\Layout\TypeResolver;
use Tests\TestCase;

class TypeResolverTest extends TestCase
{
    private function resolver(): TypeResolver
    {
        return new TypeResolver(
            typedefs: [
                'fixed_t' => 'int',
                'byte' => 'unsigned char',
                'boolean' => 'boolean',
                'actionf_p1' => 'void (*)(void *)',
                'think_t' => 'actionf_p1',
                'vec3_t' => 'int[3]',
                'point_t' => 'point_t',
                'alias_point_t' => 'point_t',
                'tagged_t' => 'struct tagged_s',
                'eventtype_t' => 'eventtype_t',
            ],
            records: [
                'point_t' => 'rec:point',
                'struct tagged_s' => 'rec:tagged',
                '__typeof__(((outer_t *) 0)->u)' => 'rec:outer.u',
            ]
        );
    }

    public function testBuiltInIntegers(): void
    {
        foreach (['char', 'signed char', 'unsigned char', 'short', 'unsigned short', 'int', 'unsigned int', 'unsigned', 'long', 'unsigned long', 'long long', 'const int', 'volatile unsigned char'] as $type)
        {
            $spelled = $this->resolver()->spell($type, 'outer_t', 'f');

            $this->assertSame(SpelledKind::Integer, $spelled->kind, $type);
            $this->assertSame([], $spelled->dims, $type);
        }
    }

    public function testTypedefsAreFollowed(): void
    {
        $this->assertSame(SpelledKind::Integer, $this->resolver()->spell('fixed_t', 'outer_t', 'f')->kind);
        $this->assertSame(SpelledKind::Integer, $this->resolver()->spell('byte', 'outer_t', 'f')->kind);
    }

    public function testAnEnumIsAnInteger(): void
    {
        $r = $this->resolver();

        $this->assertSame(SpelledKind::Integer, $r->spell('enum thing_e', 'outer_t', 'f')->kind);
        $this->assertSame(SpelledKind::Integer, $r->spell('enum (unnamed enum at a.h:3:1)', 'outer_t', 'f')->kind);
        $this->assertSame(SpelledKind::Integer, $r->spell('eventtype_t', 'outer_t', 'f')->kind, 'a typedef of an anonymous enum');
    }

    public function testPointersOfAnyKindAreScalars(): void
    {
        $r = $this->resolver();

        foreach (['char *', 'struct tagged_s *', 'point_t **', 'void *', 'const char *', 'void (*)(int)', 'void (*)()', 'actionf_p1', 'think_t', 'boolean *'] as $type)
            $this->assertSame(SpelledKind::Pointer, $r->spell($type, 'outer_t', 'f')->kind, $type);
    }

    public function testRecords(): void
    {
        $r = $this->resolver();

        $this->assertSame('rec:point', $r->spell('point_t', 'outer_t', 'f')->recordId);
        $this->assertSame('rec:point', $r->spell('alias_point_t', 'outer_t', 'f')->recordId, 'a typedef of a typedef');
        $this->assertSame('rec:tagged', $r->spell('struct tagged_s', 'outer_t', 'f')->recordId);
        $this->assertSame('rec:tagged', $r->spell('tagged_t', 'outer_t', 'f')->recordId, 'a typedef of a tag');
        $this->assertSame(SpelledKind::Record, $r->spell('const point_t', 'outer_t', 'f')->kind);
    }

    public function testAnUnnamedNestedRecordIsFoundThroughItsParentAndField(): void
    {
        $spelled = $this->resolver()->spell('union (unnamed union at a.h:148:5)', 'outer_t', 'u');

        $this->assertSame(SpelledKind::Record, $spelled->kind);
        $this->assertSame('rec:outer.u', $spelled->recordId);
    }

    public function testArrays(): void
    {
        $r = $this->resolver();

        $this->assertSame([8], $r->spell('char[8]', 'outer_t', 'f')->dims);
        $this->assertSame([2, 4], $r->spell('fixed_t[2][4]', 'outer_t', 'f')->dims);
        $this->assertSame(SpelledKind::Integer, $r->spell('fixed_t[2][4]', 'outer_t', 'f')->kind);
        $this->assertSame([3], $r->spell('point_t[3]', 'outer_t', 'f')->dims);
        $this->assertSame('rec:point', $r->spell('point_t[3]', 'outer_t', 'f')->recordId);
        $this->assertSame(SpelledKind::Pointer, $r->spell('char *[3]', 'outer_t', 'f')->kind, 'an array of pointers');
        $this->assertSame([3], $r->spell('char *[3]', 'outer_t', 'f')->dims);
    }

    public function testATypedefOfAnArrayContributesItsDimensions(): void
    {
        $r = $this->resolver();

        $this->assertSame([3], $r->spell('vec3_t', 'outer_t', 'f')->dims);
        $this->assertSame([2, 3], $r->spell('vec3_t[2]', 'outer_t', 'f')->dims, 'an array of two vec3_t');
        $this->assertSame(SpelledKind::Integer, $r->spell('vec3_t', 'outer_t', 'f')->kind);
    }

    public function testAPointerToAnArrayIsAPointer(): void
    {
        $spelled = $this->resolver()->spell('int (*)[3]', 'outer_t', 'f');

        $this->assertSame(SpelledKind::Pointer, $spelled->kind);
        $this->assertSame([], $spelled->dims);
    }

    public function testANameThatIsSeveralStructsIsRefusedRatherThanGuessed(): void
    {
        $resolver = new TypeResolver([], ['anim_t' => 'rec:last'], ['anim_t']);

        $this->expectException(TransformException::class);
        $this->expectExceptionMessageMatches('/anim_t.*more than one/');

        $resolver->spell('anim_t', 'outer_t', 'f');
    }

    public function testAnAmbiguousNameIsResolvedByTheFileThatSpellsIt(): void
    {
        $resolver = new TypeResolver([], ['anim_t' => 'rec:wi'], ['anim_t'], ['anim_t' => ['p_spec.c' => 'rec:p_spec', 'wi_stuff.c' => 'rec:wi']]);

        $this->assertSame('rec:p_spec', $resolver->spell('anim_t[10]', '', 'anims', 'p_spec.c')->recordId);
        $this->assertSame([10], $resolver->spell('anim_t[10]', '', 'anims', 'p_spec.c')->dims);
        $this->assertSame('rec:wi', $resolver->spell('anim_t', '', 'a', 'wi_stuff.c')->recordId);
    }

    public function testAnAmbiguousNameFromAFileThatDoesNotDefineItIsStillRefused(): void
    {
        $resolver = new TypeResolver([], [], ['anim_t'], ['anim_t' => ['p_spec.c' => 'rec:p_spec']]);

        $this->expectException(TransformException::class);

        $resolver->spell('anim_t', '', 'a', 'r_main.c');
    }

    public function testFloatingPointIsRefused(): void
    {
        $this->expectException(TransformException::class);
        $this->expectExceptionMessageMatches('/floating/i');

        $this->resolver()->spell('double', 'outer_t', 'f');
    }

    public function testAnIncompleteArrayIsRefused(): void
    {
        $this->expectException(TransformException::class);

        $this->resolver()->spell('int[]', 'outer_t', 'f');
    }

    public function testATypeWeKnowNothingAboutIsRefusedByName(): void
    {
        $this->expectException(TransformException::class);
        $this->expectExceptionMessageMatches('/size_t/');

        $this->resolver()->spell('size_t', 'outer_t', 'f');
    }

    public function testATypedefNamesTheRecordItIsAnAliasOf(): void
    {
        $r = $this->resolver();

        $this->assertSame('rec:point', $r->aliasOf('alias_point_t'));
        $this->assertSame('rec:tagged', $r->aliasOf('tagged_t'));
        $this->assertNull($r->aliasOf('fixed_t'));
        $this->assertNull($r->aliasOf('vec3_t'));
    }
}
