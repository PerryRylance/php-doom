<?php

namespace Tests\Unit\Globals;

use PerryRylance\PhpDoom\Elf\ElfObject;
use PerryRylance\PhpDoom\Elf\ObjectCompiler;
use PerryRylance\PhpDoom\Exceptions\TransformException;
use PerryRylance\PhpDoom\Globals\GlobalData;
use PerryRylance\PhpDoom\Globals\GlobalMatcher;
use PerryRylance\PhpDoom\Globals\ValueTypes;
use PerryRylance\PhpDoom\Index\Scope;
use PerryRylance\PhpDoom\Index\Shape;
use PerryRylance\PhpDoom\Index\Variable;
use PerryRylance\PhpDoom\Layout\ArrayType;
use PerryRylance\PhpDoom\Layout\ConstantEvaluator;
use PerryRylance\PhpDoom\Layout\IntegerType;
use PerryRylance\PhpDoom\Layout\Layout;
use PerryRylance\PhpDoom\Layout\Layouts;
use PerryRylance\PhpDoom\Layout\PointerType;
use PerryRylance\PhpDoom\Layout\RecordType;
use PerryRylance\PhpDoom\Layout\TypeResolver;
use Tests\TestCase;

class ValueTypesTest extends TestCase
{
    private const SOURCE = 'tests/Fixtures/objects/data.c';

    private static ?ElfObject $object = null;
    private static ?string $file = null;

    private static function object(): ElfObject
    {
        if (self::$object !== null)
            return self::$object;

        self::$file = sys_get_temp_dir() . '/phpdoom-types-' . bin2hex(random_bytes(4)) . '.o';

        (new ObjectCompiler(['--target=i386-linux-gnu'], 'clang-18'))->compile(self::SOURCE, self::$file);

        return self::$object = ElfObject::parse((string) file_get_contents(self::$file));
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$file !== null && is_file(self::$file))
            unlink(self::$file);

        self::$object = self::$file = null;
    }

    /**
     * @param array<string, string> $types name => C type
     * @return array<string, \PerryRylance\PhpDoom\Layout\FieldType> by variable name
     */
    private function resolve(array $types): array
    {
        $variables = [];

        foreach ($types as $name => $type)
            $variables []= new Variable($name, $name, Scope::Global, null, $type, str_contains($type, '[') ? Shape::ArrayOfScalars : Shape::Scalar, false, []);

        $items = (new GlobalMatcher())->match($variables, [self::SOURCE => self::object()])->data;

        $resolver = new TypeResolver(
            ['signed_enum_t' => 'signed_enum_t', 'unsigned_enum_t' => 'unsigned_enum_t', 'byte_t' => 'unsigned char', 'fixed_t' => 'int', 'entry_t' => 'entry_t'],
            ['entry_t' => 'rec:entry']
        );

        $layouts = new Layouts([new Layout('rec:entry', 'entry_t', false, 16, 4, [])]);
        $probes = sys_get_temp_dir() . '/phpdoom-value-probes-' . bin2hex(random_bytes(4));

        try
        {
            return (new ValueTypes($resolver, $layouts, new ConstantEvaluator(['--target=i386-linux-gnu', '-w'], 'clang-18'), $probes, (string) getcwd()))->resolve($items);
        }
        finally
        {
            foreach (glob("$probes/*") ?: [] as $file)
                unlink($file);

            if (is_dir($probes))
                rmdir($probes);
        }
    }

    public function testBuiltInTypesNeedNoQuestion(): void
    {
        $types = $this->resolve(['initialised' => 'int', 'shorts' => 'short[3]', 'name' => 'const char[5]']);

        $this->assertEquals(new IntegerType(4, true), $types['initialised']);
        $this->assertEquals(new ArrayType(new IntegerType(2, true), 3), $types['shorts']);
        $this->assertEquals(new ArrayType(new IntegerType(1, true), 5), $types['name']);
    }

    public function testTypedefsAreSeenThroughAndSignednessIsAskedOfClang(): void
    {
        $types = $this->resolve(['bytes' => 'byte_t[3]', 'fixeds' => 'fixed_t[2]', 'sgn' => 'signed_enum_t', 'uns' => 'unsigned_enum_t']);

        $this->assertEquals(new ArrayType(new IntegerType(1, false), 3), $types['bytes']);
        $this->assertEquals(new ArrayType(new IntegerType(4, true), 2), $types['fixeds']);
        $this->assertEquals(new IntegerType(4, true), $types['sgn'], 'an enum with a negative enumerator');
        $this->assertEquals(new IntegerType(4, false), $types['uns'], 'an enum without one');
    }

    public function testPointersAndArraysOfThem(): void
    {
        $types = $this->resolve(['greeting' => 'char *', 'strings' => 'char *[2]']);

        $this->assertEquals(new PointerType(), $types['greeting']);
        $this->assertEquals(new ArrayType(new PointerType(), 2), $types['strings']);
    }

    public function testAnArrayOfStructs(): void
    {
        $types = $this->resolve(['entries' => 'entry_t[2]']);

        $this->assertEquals(new ArrayType(new RecordType('rec:entry'), 2), $types['entries']);
    }

    public function testAStructThatIsNotTheSizeTheLayoutSaysIsAnError(): void
    {
        $this->expectException(TransformException::class);
        $this->expectExceptionMessageMatches('/entries/');

        $this->resolve(['entries' => 'entry_t[3]']);
    }
}
