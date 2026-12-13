<?php

namespace Tests\Unit\Emit;

use PerryRylance\PhpDoom\Emit\ImageEmitter;
use PerryRylance\PhpDoom\Globals\DataImage;
use PerryRylance\PhpDoom\Globals\GlobalNames;
use PerryRylance\PhpDoom\Index\Scope;
use PerryRylance\PhpDoom\Index\Shape;
use PerryRylance\PhpDoom\Index\Variable;
use PerryRylance\PhpDoom\Memory\Layout;
use PerryRylance\PhpDoom\Memory\Memory;
use Tests\TestCase;

class ImageEmitterTest extends TestCase
{
    private static ?string $file = null;
    private static string $source = '';

    private static function image(): DataImage
    {
        return new DataImage(
            ['states' => Layout::GUARD, 'src/a.c::local' => Layout::GUARD + 16],
            [],
            str_repeat("\0", 64),
            Layout::GUARD + 64,
            [Layout::GUARD => pack('V4', 1, 2, 3, 4), Layout::GUARD + 20 => "hi\0"],
            []
        );
    }

    private static function load(): void
    {
        if (self::$file !== null)
            return;

        $names = new GlobalNames([
            new Variable('states', 'states', Scope::Global, null, 'state_t[3]', Shape::ArrayOfRecords, true, []),
            new Variable('src/a.c::local', 'local', Scope::FileStatic, null, 'int', Shape::Scalar, true, []),
        ]);

        self::$source = (new ImageEmitter($names))->emit(self::image());
        self::$file = sys_get_temp_dir() . '/phpdoom-image-emit-' . bin2hex(random_bytes(4)) . '.php';

        file_put_contents(self::$file, self::$source);

        require self::$file;
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$file !== null && is_file(self::$file))
            unlink(self::$file);

        self::$file = null;
        self::$source = '';
    }

    public function testEveryGlobalInMemoryHasAnAddressConstant(): void
    {
        self::load();

        $this->assertSame(Layout::GUARD, constant('Doom\A::STATES'));
        $this->assertSame(Layout::GUARD + 16, constant('Doom\A::A_LOCAL'));
    }

    public function testTheImageSaysWhereItStartsAndEnds(): void
    {
        self::load();

        $this->assertSame(Layout::GUARD, constant('Doom\Image::START'));
        $this->assertSame(Layout::GUARD + 64, constant('Doom\Image::END'));
    }

    public function testLoadingItIntoMemoryPutsTheInitialBytesWhereTheyBelongAndLeavesTheRestZero(): void
    {
        self::load();

        $memory = new Memory(Layout::GUARD + 4096, Layout::GUARD);

        /** @var callable $load */
        $load = ['Doom\Image', 'load'];
        $load($memory);

        $this->assertSame(pack('V4', 1, 2, 3, 4), $memory->readBytes(Layout::GUARD, 16));
        $this->assertSame("\0\0\0\0", $memory->readBytes(Layout::GUARD + 16, 4));
        $this->assertSame('hi', $memory->readCString(Layout::GUARD + 20));
    }

    public function testTheOutputIsGeneratedAndDoesNotChange(): void
    {
        self::load();

        $names = new GlobalNames([
            new Variable('states', 'states', Scope::Global, null, 'state_t[3]', Shape::ArrayOfRecords, true, []),
            new Variable('src/a.c::local', 'local', Scope::FileStatic, null, 'int', Shape::Scalar, true, []),
        ]);

        $this->assertStringContainsString('Generated', self::$source);
        $this->assertSame(self::$source, (new ImageEmitter($names))->emit(self::image()));
    }
}
