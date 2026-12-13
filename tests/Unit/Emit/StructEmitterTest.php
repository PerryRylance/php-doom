<?php

namespace Tests\Unit\Emit;

use PerryRylance\PhpDoom\Emit\StructEmitter;
use PerryRylance\PhpDoom\Emit\StructNames;
use PerryRylance\PhpDoom\Exceptions\TransformException;
use PerryRylance\PhpDoom\Layout\ArrayType;
use PerryRylance\PhpDoom\Layout\IntegerType;
use PerryRylance\PhpDoom\Layout\Layout;
use PerryRylance\PhpDoom\Layout\LayoutField;
use PerryRylance\PhpDoom\Layout\Layouts;
use PerryRylance\PhpDoom\Layout\RecordType;
use ReflectionClass;
use Tests\Unit\Struct\StructTestCase;

class StructEmitterTest extends StructTestCase
{
    private static ?string $file = null;

    /**
     * Generated and loaded once: a class can only be declared once per process.
     */
    private static function generated(): string
    {
        if (self::$file !== null)
            return self::$file;

        $source = (new StructEmitter(self::layouts()))->emit();

        self::$file = sys_get_temp_dir() . '/phpdoom-structs-' . bin2hex(random_bytes(4)) . '.php';
        file_put_contents(self::$file, $source);

        require self::$file;

        return $source;
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$file !== null && is_file(self::$file))
            unlink(self::$file);

        self::$file = null;

        parent::tearDownAfterClass();
    }

    /**
     * @return array<string, int>
     */
    private function constants(string $class): array
    {
        self::generated();

        /** @var class-string $name */
        $name = "Doom\\$class";

        $constants = (new ReflectionClass($name))->getConstants();

        return array_map(fn(mixed $v) => is_int($v) ? $v : $this->fail("$class has a constant that is not an int"), $constants);
    }

    public function testItIsTheStructsNamespaceAndSaysItIsGenerated(): void
    {
        $source = self::generated();

        $this->assertStringStartsWith("<?php\n", $source);
        $this->assertStringContainsString('namespace Doom;', $source);
        $this->assertStringContainsString('Generated', $source);
    }

    public function testEveryStructHasAClassWithItsSizeAndAlignment(): void
    {
        $names = new StructNames(self::layouts());

        foreach (self::layouts()->all() as $layout)
        {
            $constants = $this->constants($names->of($layout));

            $this->assertSame($layout->size, $constants['SIZEOF'], $layout->type);
            $this->assertSame($layout->align, $constants['ALIGNOF'], $layout->type);
        }
    }

    public function testEveryFieldIsAnOffset(): void
    {
        $names = new StructNames(self::layouts());

        foreach (self::layouts()->all() as $layout)
        {
            $constants = $this->constants($names->of($layout));

            foreach ($layout->fields as $field)
                $this->assertSame($field->offset, $constants[strtoupper($field->name)], "$layout->type.$field->name");
        }
    }

    public function testTheOffsetsAreTheOnesTheTranslatorWouldAsk(): void
    {
        $layouts = self::layouts();
        $constants = $this->constants('mixed_s');

        $this->assertSame($layouts->offsetof('mixed_t', 'wide'), $constants['WIDE']);
        $this->assertSame($layouts->offsetof('mixed_t', 'pads'), $constants['PADS']);
        $this->assertSame($layouts->sizeof('mixed_t'), $constants['SIZEOF']);
    }

    public function testArraysHaveACountAndAStrideForEveryDimension(): void
    {
        $constants = $this->constants('mixed_s');

        $this->assertSame(5, $constants['BYTES_COUNT']);
        $this->assertSame(1, $constants['BYTES_STRIDE']);

        // NB: fixed_t grid[2][3]: two rows of 12 bytes, three cells of 4
        $this->assertSame(2, $constants['GRID_COUNT']);
        $this->assertSame(12, $constants['GRID_STRIDE']);
        $this->assertSame(3, $constants['GRID_COUNT_2']);
        $this->assertSame(4, $constants['GRID_STRIDE_2']);

        $this->assertSame(2, $constants['PADS_COUNT']);
        $this->assertSame(8, $constants['PADS_STRIDE'], 'the size of padded_t');
        $this->assertArrayNotHasKey('PADS_COUNT_2', $constants);
        $this->assertArrayNotHasKey('SC_COUNT', $constants, 'a scalar has no count');
    }

    public function testAnUnnamedNestedUnionIsNamedAfterItsParentAndField(): void
    {
        $names = new StructNames(self::layouts());

        $this->assertSame('mixed_s_overlay', $names->of(self::layouts()->get(self::layouts()->typeAt('mixed_t', 'overlay') instanceof RecordType ? self::layouts()->typeAt('mixed_t', 'overlay')->id : '')));

        $constants = $this->constants('mixed_s_overlay');

        $this->assertSame(4, $constants['SIZEOF']);
        $this->assertSame(0, $constants['WHOLE']);
        $this->assertSame(0, $constants['HALVES']);
        $this->assertSame(2, $constants['HALVES_STRIDE']);
    }

    public function testATypedefedStructIsNamedByItsTypedefAndATaggedOneByItsTag(): void
    {
        $names = new StructNames(self::layouts());

        $this->assertSame('padded_t', $names->of(self::layouts()->find('padded_t')), 'a typedef of an anonymous struct, and then of that');
        $this->assertSame('tagged_s', $names->of(self::layouts()->find('struct tagged_s')));
        $this->assertSame('mixed_s', $names->of(self::layouts()->find('mixed_t')), 'the tag wins over the typedef, which is what C code reads as');
    }

    public function testEveryNameAnAliasGoesByFindsTheSameClass(): void
    {
        $names = new StructNames(self::layouts());

        $this->assertSame($names->of(self::layouts()->find('padded_t')), $names->named('padded_alias_t'));
        $this->assertSame('mixed_s', $names->named('mixed_t'));
        $this->assertSame('mixed_s', $names->named('struct mixed_s'));
    }

    public function testTwoStructsWithTheSameNameInDifferentFilesAreToldApartByFile(): void
    {
        $layouts = new Layouts([
            new Layout('src/p_spec.c:68:RecordDecl:', 'anim_t', false, 24, 4, [new LayoutField('a', 0, 4, new IntegerType(4, true))]),
            new Layout('src/wi_stuff.c:174:RecordDecl:', 'anim_t', false, 40, 4, [new LayoutField('b', 0, 4, new IntegerType(4, true))]),
        ]);

        $names = new StructNames($layouts);

        $this->assertSame('p_spec_anim_t', $names->of($layouts->get('src/p_spec.c:68:RecordDecl:')));
        $this->assertSame('wi_stuff_anim_t', $names->of($layouts->get('src/wi_stuff.c:174:RecordDecl:')));
    }

    public function testClassNamesThatDifferOnlyByCaseAreAnError(): void
    {
        // NB: PHP class names are case-insensitive
        $layouts = new Layouts([
            new Layout('a.h:1:RecordDecl:Foo', 'struct Foo', false, 4, 4, []),
            new Layout('b.h:1:RecordDecl:foo', 'struct foo', false, 4, 4, []),
        ]);

        $this->expectException(TransformException::class);
        $this->expectExceptionMessageMatches('/Foo.*foo|foo.*Foo/');

        new StructNames($layouts);
    }

    public function testAFieldWhoseConstantWouldCollideIsAnErrorNotASilentOverwrite(): void
    {
        $int = new IntegerType(4, true);

        foreach ([
            [[new LayoutField('x', 0, 4, $int), new LayoutField('X', 4, 4, $int)], 'X'],
            [[new LayoutField('sizeof', 0, 4, $int)], 'SIZEOF'],
            [[new LayoutField('class', 0, 4, $int)], 'CLASS'],
            [[new LayoutField('a', 0, 8, new ArrayType($int, 2)), new LayoutField('a_count', 8, 4, $int)], 'A_COUNT'],
        ] as [$fields, $constant])
        {
            $layouts = new Layouts([new Layout('a.h:1:RecordDecl:s', 'struct s', false, 16, 4, $fields)]);

            try
            {
                (new StructEmitter($layouts))->emit();

                $this->fail("$constant should have been refused");
            }
            catch (TransformException $e)
            {
                $this->assertStringContainsString($constant, $e->getMessage());
            }
        }
    }

    public function testTheSameLayoutsAlwaysEmitTheSameBytes(): void
    {
        $this->assertSame((new StructEmitter(self::layouts()))->emit(), (new StructEmitter(self::layouts()))->emit());
    }
}
