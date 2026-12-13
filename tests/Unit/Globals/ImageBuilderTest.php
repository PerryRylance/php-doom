<?php

namespace Tests\Unit\Globals;

use PerryRylance\PhpDoom\Elf\ElfObject;
use PerryRylance\PhpDoom\Elf\ObjectCompiler;
use PerryRylance\PhpDoom\Exceptions\TransformException;
use PerryRylance\PhpDoom\Globals\DataImage;
use PerryRylance\PhpDoom\Globals\FunctionTable;
use PerryRylance\PhpDoom\Globals\GlobalMatcher;
use PerryRylance\PhpDoom\Globals\ImageBuilder;
use PerryRylance\PhpDoom\Index\Scope;
use PerryRylance\PhpDoom\Index\Shape;
use PerryRylance\PhpDoom\Index\Variable;
use PerryRylance\PhpDoom\Memory\Layout;
use Tests\TestCase;

class ImageBuilderTest extends TestCase
{
    private const SOURCE = 'tests/Fixtures/objects/data.c';

    private static ?ElfObject $object = null;
    private static ?string $file = null;

    private static function object(): ElfObject
    {
        if (self::$object !== null)
            return self::$object;

        self::$file = sys_get_temp_dir() . '/phpdoom-image-' . bin2hex(random_bytes(4)) . '.o';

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
     * @param list<string> $inMemory names of the globals that escape and so live in memory
     * @return list<Variable>
     */
    private function variables(array $inMemory): array
    {
        $names = ['initialised', 'zeroed', 'shorts', 'name', 'table', 'pointer_into_table', 'greeting', 'entries', 'sgn', 'uns', 'bytes', 'fixeds', 'strings'];

        return array_map(fn(string $n) => new Variable($n, $n, Scope::Global, null, 'int', Shape::ArrayOfScalars, in_array($n, $inMemory, true), []), $names);
    }

    /**
     * @param list<string> $inMemory
     */
    private function build(array $inMemory): DataImage
    {
        $match = (new GlobalMatcher())->match($this->variables($inMemory), [self::SOURCE => self::object()]);

        return (new ImageBuilder(new FunctionTable(['function', 'other'])))->build($match);
    }

    private function word(DataImage $image, int $address): int
    {
        $v = unpack('V', $image->image, $address - Layout::GUARD);

        return is_array($v) && is_int($v[1]) ? $v[1] : $this->fail('No word at ' . $address);
    }

    public function testEachGlobalInMemoryGetsAnAlignedAddressAndItsInitialBytes(): void
    {
        $image = $this->build(['table', 'shorts', 'initialised']);

        $this->assertSame(['initialised', 'shorts', 'table'], array_keys($image->addresses));

        foreach ($image->addresses as $address)
            $this->assertGreaterThanOrEqual(Layout::GUARD, $address);

        $this->assertSame(0x12345678, $this->word($image, $image->addresses['initialised']));
        $this->assertSame(30, $this->word($image, $image->addresses['table'] + 8));
        $this->assertSame(0, $this->word($image, $image->addresses['table']) - 10);
        $this->assertSame(0, $image->addresses['table'] % 4);
        $this->assertSame(0, $image->addresses['initialised'] % 4);
    }

    public function testNothingInMemoryDoesNotOverlap(): void
    {
        $image = $this->build(['table', 'shorts', 'initialised', 'entries', 'zeroed']);
        $sizes = ['table' => 16, 'shorts' => 6, 'initialised' => 4, 'entries' => 32, 'zeroed' => 4];

        $ranges = [];

        foreach ($image->addresses as $name => $address)
            $ranges[$address] = $address + $sizes[$name];

        ksort($ranges);

        $previous = 0;

        foreach ($ranges as $start => $end)
        {
            $this->assertGreaterThanOrEqual($previous, $start);
            $previous = $end;
        }
    }

    public function testAPointerToAnotherGlobalBecomesItsAddressPlusTheOffset(): void
    {
        $image = $this->build(['table', 'pointer_into_table']);

        $this->assertSame($image->addresses['table'] + 8, $this->word($image, $image->addresses['pointer_into_table']));
    }

    public function testAPointerInAVariableOutOfMemoryIsResolvedToo(): void
    {
        $image = $this->build(['table']);

        $this->assertArrayNotHasKey('pointer_into_table', $image->addresses);
        $this->assertSame(pack('V', $image->addresses['table'] + 8), $image->values['pointer_into_table']);
    }

    public function testAStringLiteralIsInTheImageAndTheSameLiteralIsOneAddress(): void
    {
        $image = $this->build(['table']);

        $address = unpack('V', $image->values['greeting']);

        $this->assertIsArray($address);
        $this->assertIsInt($address[1]);
        $this->assertSame("hello\0", substr($image->image, $address[1] - Layout::GUARD, 6));
    }

    public function testStructsOfPointersAreFilledInFieldByField(): void
    {
        $image = $this->build(['entries', 'table']);
        $entries = $image->addresses['entries'];

        // NB: entry_t is { char *label; int (*action)(int); int *where; short id }, 16 bytes
        $label = $this->word($image, $entries);
        $this->assertSame("first\0", substr($image->image, $label - Layout::GUARD, 6));
        $this->assertSame(2, $this->word($image, $entries + 4), 'other is function 2 of function, other');
        $this->assertSame($image->addresses['table'] + 4, $this->word($image, $entries + 8));
        $this->assertSame(1, $this->word($image, $entries + 20), 'function is function 1');
        $this->assertSame(0, $this->word($image, $entries + 24), 'NULL is still 0');
        $this->assertEqualsCanonicalizing(['function', 'other'], array_keys($image->functions));
    }

    public function testAZeroedGlobalIsZerosInTheImage(): void
    {
        $image = $this->build(['zeroed', 'initialised', 'table']);

        $this->assertSame(0, $this->word($image, $image->addresses['zeroed']));
    }

    public function testVariablesOutOfMemoryComeBackAsTheirBytes(): void
    {
        $image = $this->build(['table']);

        $this->assertSame(pack('V', 0x12345678), $image->values['initialised']);
        $this->assertSame("doom\0", $image->values['name']);
        $this->assertArrayNotHasKey('table', $image->values);
    }

    public function testAPointerAtSomethingNotInMemoryIsAnError(): void
    {
        $this->expectException(TransformException::class);
        $this->expectExceptionMessageMatches('/table.*not in memory/');

        $this->build(['pointer_into_table']);
    }

    public function testAFunctionNobodyKnowsIsAnError(): void
    {
        $match = (new GlobalMatcher())->match($this->variables(['entries', 'table']), [self::SOURCE => self::object()]);

        $this->expectException(TransformException::class);
        $this->expectExceptionMessageMatches('/function/');

        (new ImageBuilder(new FunctionTable(['other'])))->build($match);
    }

    public function testTheSameInputMakesTheSameImage(): void
    {
        $this->assertSame($this->build(['entries', 'table'])->image, $this->build(['entries', 'table'])->image);
    }

    public function testFunctionIndexesAreOneBasedAndSorted(): void
    {
        $table = new FunctionTable(['b', 'a', 'b']);

        $this->assertSame(1, $table->indexOf('a'));
        $this->assertSame(2, $table->indexOf('b'));
        $this->assertSame('b', $table->nameOf(2));
        $this->assertSame(['a', 'b'], $table->names());
    }
}
