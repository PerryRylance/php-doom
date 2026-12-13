<?php

namespace Tests\Unit\Emit;

use PerryRylance\PhpDoom\Emit\EnumEmitter;
use PerryRylance\PhpDoom\Enum\Enumeration;
use PerryRylance\PhpDoom\Enum\Enumerations;
use PerryRylance\PhpDoom\Enum\Enumerator;
use PerryRylance\PhpDoom\Enum\EnumProber;
use PerryRylance\PhpDoom\Exceptions\TransformException;
use Tests\Unit\Struct\StructTestCase;

class EnumEmitterTest extends StructTestCase
{
    private static ?string $file = null;
    private static ?string $source = null;
    private static ?Enumerations $enums = null;

    private static function load(): void
    {
        if (self::$file !== null)
            return;

        (new EnumProber(self::clangArguments(), 'clang-18'))->run(self::index(), self::probes('enum-emit'));

        self::$enums = Enumerations::load(self::index() . '/enums.json');
        self::$source = (new EnumEmitter(self::$enums))->emit();
        self::$file = sys_get_temp_dir() . '/phpdoom-enums-' . bin2hex(random_bytes(4)) . '.php';

        file_put_contents(self::$file, self::$source);

        require self::$file;
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$file !== null && is_file(self::$file))
            unlink(self::$file);

        self::$file = self::$source = self::$enums = null;

        parent::tearDownAfterClass();
    }

    public function testEveryEnumeratorIsAConstantOfItsValue(): void
    {
        self::load();

        $count = 0;

        foreach ((self::$enums ?? $this->fail())->all() as $enum)
            foreach ($enum->constants as $constant)
            {
                if (in_array(strtolower($constant->name), ['true', 'false', 'null'], true))
                    continue;

                $this->assertTrue(defined("Doom\\{$constant->name}"), $constant->name);
                $this->assertSame($constant->value, constant("Doom\\{$constant->name}"), $constant->name);

                $count++;
            }

        $this->assertGreaterThan(15, $count);
    }

    public function testNegativeAndImplicitValuesComeThrough(): void
    {
        self::load();

        $this->assertSame(-5, constant('Doom\C_NEGATIVE'));
        $this->assertSame(-4, constant('Doom\C_NEXT'));
        $this->assertSame(81, constant('Doom\C_EXPRESSION'));
        $this->assertSame(0x7fffffff, constant('Doom\C_BIG'));
    }

    public function testNamesPhpReservesAreLeftOutAndSaidSo(): void
    {
        self::load();

        $this->assertFalse(defined('Doom\true'));
        $this->assertFalse(defined('Doom\false'));
        $this->assertStringContainsString('// false = 0', (string) self::$source);
        $this->assertStringContainsString('inline', (string) self::$source);
    }

    public function testEnumsAreGroupedAndNamed(): void
    {
        self::load();

        $source = (string) self::$source;

        $this->assertStringContainsString('// counting_e, tests/Fixtures/layout/types.h', $source);
        $this->assertStringContainsString('// typedefed_enum_t, ', $source);
        $this->assertStringContainsString('namespace Doom;', $source);
        $this->assertStringContainsString('Generated', $source);
    }

    public function testConstantsAreDeclaredWithConstNotDefine(): void
    {
        self::load();

        $this->assertStringContainsString('const C_FIRST = 0;', (string) self::$source);
        $this->assertStringNotContainsString('define(', (string) self::$source);
    }

    public function testANameThatIsNotAValidIdentifierIsAnError(): void
    {
        $this->expectException(TransformException::class);

        (new EnumEmitter(new Enumerations([new Enumeration('a.h:1:EnumDecl:', 'a', 'a.h', [new Enumerator('not valid', 1)])])))->emit();
    }

    public function testTheSameInputIsTheSameOutput(): void
    {
        self::load();

        $this->assertSame(self::$source, (new EnumEmitter(self::$enums ?? $this->fail()))->emit());
    }
}
