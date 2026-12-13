<?php

namespace Tests\Unit\Elf;

use PerryRylance\PhpDoom\Elf\ElfObject;
use PerryRylance\PhpDoom\Elf\ObjectCompiler;
use PerryRylance\PhpDoom\Exceptions\TransformException;
use Tests\TestCase;

class ElfObjectTest extends TestCase
{
    private static ?ElfObject $object = null;
    private static ?string $file = null;

    private static function object(): ElfObject
    {
        if (self::$object !== null)
            return self::$object;

        self::$file = sys_get_temp_dir() . '/phpdoom-elf-' . bin2hex(random_bytes(4)) . '.o';

        (new ObjectCompiler(['--target=i386-linux-gnu'], 'clang-18'))->compile('tests/Fixtures/objects/data.c', self::$file);

        return self::$object = ElfObject::parse((string) file_get_contents(self::$file));
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$file !== null && is_file(self::$file))
            unlink(self::$file);

        self::$object = self::$file = null;
    }

    public function testADefinedVariableHasItsSizeAndItsBytes(): void
    {
        $o = self::object();

        $this->assertSame(4, $o->symbol('initialised')->size);
        $this->assertSame(pack('V', 0x12345678), $o->bytesOf('initialised'));
        $this->assertSame(pack('v3', 1, 0xFFFE, 3), $o->bytesOf('shorts'));
        $this->assertSame("doom\0", $o->bytesOf('name'));
    }

    public function testAZeroedVariableHasZeroBytesAlthoughItHasNone(): void
    {
        $o = self::object();

        $this->assertSame(4, $o->symbol('zeroed')->size);
        $this->assertSame("\0\0\0\0", $o->bytesOf('zeroed'));
        $this->assertTrue($o->isZeroInitialised('zeroed'));
        $this->assertFalse($o->isZeroInitialised('initialised'));
    }

    public function testFunctionsAreNotData(): void
    {
        $names = array_map(fn($s) => $s->name, self::object()->dataSymbols());

        $this->assertContains('initialised', $names);
        $this->assertContains('entries', $names);
        $this->assertNotContains('other', $names);
        $this->assertNotContains('uses_static', $names);
    }

    public function testStaticsAreMarkedLocalAndStaticLocalsAreNamedForTheirFunction(): void
    {
        $o = self::object();

        $this->assertFalse($o->symbol('hidden')->isGlobal);
        $this->assertTrue($o->symbol('initialised')->isGlobal);

        $names = array_map(fn($s) => $s->name, $o->dataSymbols());
        $this->assertNotSame([], preg_grep('/^uses_static\.counter(\.\d+)?$/', $names));
        $this->assertNotSame([], preg_grep('/^uses_static\.buffer(\.\d+)?$/', $names));
    }

    public function testAPointerIsARelocationAgainstTheThingItPointsAt(): void
    {
        $o = self::object();

        $relocations = $o->relocationsOf('pointer_into_table');

        $this->assertCount(1, $relocations);
        $this->assertSame(0, $relocations[0]->offset);
        $this->assertSame('table', $relocations[0]->symbol->name);
        $this->assertSame(8, $relocations[0]->addend, '&table[2]: the addend is the byte offset, taken from the bytes');
    }

    public function testStringLiteralsAreRelocationsIntoTheirSectionWithTheOffsetAsAddend(): void
    {
        $o = self::object();

        $relocations = $o->relocationsOf('greeting');

        $this->assertCount(1, $relocations);
        $this->assertSame("hello\0", $o->bytesAt($relocations[0]->symbol, $relocations[0]->addend, 6));
    }

    public function testEveryRelocationInAStructArrayIsFoundWithItsOffset(): void
    {
        $o = self::object();

        $found = [];

        foreach ($o->relocationsOf('entries') as $r)
            $found[$r->offset] = $r->symbol->name . '+' . $r->addend;

        // NB: entry_t is { char *label; int (*action)(int); int *where; short id } = 16 bytes
        $this->assertSame('other+0', $found[4]);
        $this->assertSame('table+4', $found[8]);
        $this->assertSame('function+0', $found[20]);
        $this->assertArrayNotHasKey(24, $found, 'a null pointer is no relocation');
        $this->assertArrayHasKey(0, $found);
        $this->assertArrayHasKey(16, $found);
    }

    public function testAnUndefinedSymbolIsReportedAsSuch(): void
    {
        $this->assertTrue(self::object()->symbol('function')->isUndefined);
        $this->assertFalse(self::object()->symbol('other')->isUndefined);
    }

    public function testSomethingThatIsNotAnObjectIsRefused(): void
    {
        $this->expectException(TransformException::class);

        ElfObject::parse("not an elf file at all, but long enough to have a header in it, honestly.....");
    }

    public function testA64BitObjectIsRefused(): void
    {
        $this->expectException(TransformException::class);
        $this->expectExceptionMessageMatches('/32-bit/');

        $header = "\x7FELF\x02\x01\x01" . str_repeat("\0", 57);

        ElfObject::parse($header);
    }

    public function testAnUnknownSymbolIsAnError(): void
    {
        $this->expectException(TransformException::class);
        $this->expectExceptionMessageMatches('/nosuchsymbol/');

        self::object()->symbol('nosuchsymbol');
    }
}
