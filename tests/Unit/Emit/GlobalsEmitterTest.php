<?php

namespace Tests\Unit\Emit;

use PerryRylance\PhpDoom\Emit\GlobalsEmitter;
use PerryRylance\PhpDoom\Globals\GlobalNames;
use PerryRylance\PhpDoom\Index\Scope;
use PerryRylance\PhpDoom\Index\Shape;
use PerryRylance\PhpDoom\Index\Variable;
use Tests\TestCase;

class GlobalsEmitterTest extends TestCase
{
    private static ?string $file = null;
    private static string $source = '';

    /**
     * @return array<string, mixed>
     */
    private static function values(): array
    {
        return [
            'dc_x' => 0,
            'viewangle' => -5,
            'big' => 0xFFFFFFFF,
            'src/a.c::plr' => 7,
            'table' => [1, -2, 3],
            'zeros' => array_fill(0, 40, 0),
            'grid' => [[1, 2], [3, 4]],
            'records' => [['x' => 1, 'y' => [5, 6]], ['x' => 2, 'y' => [7, 8]]],
            'long' => range(1, 40),
            'empty' => [],
        ];
    }

    private static function names(): GlobalNames
    {
        $variables = [];

        foreach (array_keys(self::values()) as $key)
            $variables []= str_contains($key, '::')
                ? new Variable($key, 'plr', Scope::FileStatic, null, 'int', Shape::Scalar, false, [])
                : new Variable($key, $key, Scope::Global, null, 'int', Shape::Scalar, false, []);

        return new GlobalNames($variables);
    }

    private static function load(): void
    {
        if (self::$file !== null)
            return;

        self::$source = (new GlobalsEmitter(self::names()))->emit(self::values());
        self::$file = sys_get_temp_dir() . '/phpdoom-globals-' . bin2hex(random_bytes(4)) . '.php';

        file_put_contents(self::$file, self::$source);

        // NB: These are the globals of the generated program, which is a file that sets them when it is loaded
        unset($GLOBALS['dc_x'], $GLOBALS['table']);

        require self::$file;
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$file !== null && is_file(self::$file))
            unlink(self::$file);

        foreach (array_keys(self::values()) as $key)
            unset($GLOBALS[strtolower((string) preg_replace('/^.*[\/:]/', '', $key))], $GLOBALS['a_plr']);

        self::$file = null;
        self::$source = '';
    }

    public function testEveryGlobalHasAKeyConstantThatIsItsNameInLowerCase(): void
    {
        self::load();

        $this->assertSame('dc_x', constant('Doom\G::DC_X'));
        $this->assertSame('a_plr', constant('Doom\G::A_PLR'));
    }

    public function testValuesAreSetUnderTheirKeys(): void
    {
        self::load();

        $this->assertSame(0, $GLOBALS['dc_x']);
        $this->assertSame(-5, $GLOBALS['viewangle']);
        $this->assertSame(0xFFFFFFFF, $GLOBALS['big']);
        $this->assertSame(7, $GLOBALS['a_plr']);
    }

    public function testArraysOfEveryShapeComeBackAsTheyWentIn(): void
    {
        self::load();

        $values = self::values();

        foreach (['table', 'zeros', 'grid', 'records', 'long', 'empty'] as $key)
            $this->assertSame($values[$key], $GLOBALS[$key], $key);
    }

    public function testALongRunOfOneValueIsWrittenAsAFillNotAListOfThem(): void
    {
        self::load();

        $this->assertStringContainsString('array_fill(0, 40, 0)', self::$source);
        $this->assertStringNotContainsString('0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0', self::$source);
    }

    public function testLongListsAreWrappedAndTheCodeIsGenerated(): void
    {
        self::load();

        $this->assertStringContainsString('Generated', self::$source);
        $this->assertLessThan(200, max(array_map('strlen', explode("\n", self::$source))));
    }

    public function testTheSameInputIsTheSameOutput(): void
    {
        self::load();

        $this->assertSame(self::$source, (new GlobalsEmitter(self::names()))->emit(self::values()));
    }
}
