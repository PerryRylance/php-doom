<?php

namespace Tests\Unit\Struct;

use InvalidArgumentException;
use PerryRylance\PhpDoom\Layout\ArrayType;
use PerryRylance\PhpDoom\Layout\ConstantEvaluator;
use PerryRylance\PhpDoom\Layout\IntegerType;
use PerryRylance\PhpDoom\Layout\Layouts;
use PerryRylance\PhpDoom\Layout\PointerType;

class LayoutsTest extends StructTestCase
{
    public function testStructsAreFoundByTagByTypedefAndById(): void
    {
        $layouts = self::layouts();

        $byTag = $layouts->find('struct tagged_s');
        $byTypedef = $layouts->find('mixed_t');

        $this->assertSame($layouts->get($byTag->id), $byTag);
        $this->assertSame('struct mixed_s', $byTypedef->type);
        $this->assertSame($byTypedef, $layouts->find('struct mixed_s'));
    }

    public function testSizeof(): void
    {
        $layouts = self::layouts();

        $this->assertSame(8, $layouts->sizeof('padded_t'));
        $this->assertSame(8, $layouts->sizeof('padded_alias_t'));
        $this->assertSame(52, $layouts->sizeof('nested_t'));
    }

    public function testAnUnknownNameIsAnError(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/no_such_t/');

        self::layouts()->find('no_such_t');
    }

    public function testOffsetofFollowsFieldsArraysAndNesting(): void
    {
        $layouts = self::layouts();

        $pads = $layouts->offsetof('mixed_t', 'pads');
        $nested = $layouts->offsetof('mixed_t', 'nested');

        $this->assertSame($pads + 12, $layouts->offsetof('mixed_t', 'pads[1].i'));
        $this->assertSame($nested + 4 + 2, $layouts->offsetof('mixed_t', 'nested.u.c[2]'));
        $this->assertSame($layouts->offsetof('mixed_t', 'grid') + 4 * (1 * 3 + 2), $layouts->offsetof('mixed_t', 'grid[1][2]'));
        $this->assertSame($layouts->offsetof('mixed_t', 'overlay') + 2, $layouts->offsetof('mixed_t', 'overlay.halves[1]'));
    }

    public function testOffsetofAgreesWithClang(): void
    {
        // NB: Asking clang the same question a second way, so this is not our arithmetic checked against itself
        $paths = ['sc', 'wide', 'bytes[4]', 'grid[1][2]', 'grid[0][1]', 'vec[2]', 'pads[1].i', 'pads[0].c', 'nested.u.c[2]', 'nested.named.y', 'nested.array[2].i', 'nested.array[1]', 'overlay.halves[1]', 'str', 'cb'];

        $source = '#include "' . getcwd() . '/' . self::ROOT . "types.h\"\n";

        foreach ($paths as $i => $path)
            $source .= "enum { phpdoom_$i = __builtin_offsetof(mixed_t, $path) };\n";

        $file = sys_get_temp_dir() . '/phpdoom-offsets-' . bin2hex(random_bytes(4)) . '.c';
        file_put_contents($file, $source);

        try
        {
            $constants = (new ConstantEvaluator(self::clangArguments(), 'clang-18'))->evaluate($file);
        }
        finally
        {
            unlink($file);
        }

        foreach ($paths as $i => $path)
            $this->assertSame($constants["phpdoom_$i"], self::layouts()->offsetof('mixed_t', $path), $path);
    }

    public function testTypeAt(): void
    {
        $layouts = self::layouts();

        $this->assertEquals(new IntegerType(2, false), $layouts->typeAt('mixed_t', 'us'));
        $this->assertEquals(new IntegerType(4, true), $layouts->typeAt('mixed_t', 'grid[1][2]'));
        $this->assertEquals(new ArrayType(new IntegerType(4, true), 3), $layouts->typeAt('mixed_t', 'grid[1]'));
        $this->assertEquals(new IntegerType(4, true), $layouts->typeAt('mixed_t', 'pads[0].i'));
        $this->assertEquals(new PointerType(), $layouts->typeAt('mixed_t', 'str'));
    }

    public function testSizeOfAType(): void
    {
        $layouts = self::layouts();

        $this->assertSame(24, $layouts->sizeOfType($layouts->typeAt('mixed_t', 'grid')));
        $this->assertSame(16, $layouts->sizeOfType($layouts->typeAt('mixed_t', 'pads')));
        $this->assertSame(4, $layouts->sizeOfType(new PointerType()));
    }

    public function testABadPathIsAnErrorThatSaysWhere(): void
    {
        foreach (['nosuchfield', 'grid[2][0]', 'sc.x', 'grid.x', 'pads[0', 'pads[-1]', 'i[0]'] as $path)
        {
            try
            {
                self::layouts()->offsetof('mixed_t', $path);

                $this->fail("$path should have been refused");
            }
            catch (InvalidArgumentException $e)
            {
                $this->assertStringContainsString($path, $e->getMessage());
            }
        }
    }

    public function testLoadingAMissingFileIsAnError(): void
    {
        $this->expectException(InvalidArgumentException::class);

        Layouts::load(sys_get_temp_dir() . '/phpdoom-no-layouts.json');
    }
}
