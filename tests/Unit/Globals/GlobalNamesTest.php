<?php

namespace Tests\Unit\Globals;

use PerryRylance\PhpDoom\Exceptions\TransformException;
use PerryRylance\PhpDoom\Globals\GlobalNames;
use PerryRylance\PhpDoom\Index\Scope;
use PerryRylance\PhpDoom\Index\Shape;
use PerryRylance\PhpDoom\Index\Variable;
use Tests\TestCase;

class GlobalNamesTest extends TestCase
{
    private function variable(string $key, string $name, Scope $scope, ?string $function = null): Variable
    {
        return new Variable($key, $name, $scope, $function, 'int', Shape::Scalar, false, []);
    }

    public function testAGlobalIsItsOwnNameInCapitals(): void
    {
        $names = new GlobalNames([$this->variable('dc_x', 'dc_x', Scope::Global)]);

        $this->assertSame('DC_X', $names->constantOf('dc_x'));
        $this->assertSame('dc_x', $names->keyOf('dc_x'), 'the key is the constant in lower case, as the conventions say');
    }

    public function testAFileStaticIsPrefixedWithItsFile(): void
    {
        $names = new GlobalNames([
            $this->variable('src/am_map.c::plr', 'plr', Scope::FileStatic),
            $this->variable('src/hu_stuff.c::plr', 'plr', Scope::FileStatic),
        ]);

        $this->assertSame('AM_MAP_PLR', $names->constantOf('src/am_map.c::plr'));
        $this->assertSame('HU_STUFF_PLR', $names->constantOf('src/hu_stuff.c::plr'));
    }

    public function testAStaticLocalIsPrefixedWithItsFunctionAndTwoOfTheSameNameAreNumbered(): void
    {
        $names = new GlobalNames([
            $this->variable('src/a.c:200:VarDecl:tick', 'tick', Scope::StaticLocal, 'AM_Start'),
            $this->variable('src/a.c:100:VarDecl:tick', 'tick', Scope::StaticLocal, 'AM_Start'),
            $this->variable('src/a.c:900:VarDecl:lastlevel', 'lastlevel', Scope::StaticLocal, 'AM_Start'),
        ]);

        $this->assertSame('AM_START_TICK', $names->constantOf('src/a.c:100:VarDecl:tick'), 'the first declared');
        $this->assertSame('AM_START_TICK_2', $names->constantOf('src/a.c:200:VarDecl:tick'));
        $this->assertSame('AM_START_LASTLEVEL', $names->constantOf('src/a.c:900:VarDecl:lastlevel'));
    }

    public function testTwoNamesThatAreTheSameInCapitalsAreAnErrorNotAnOverwrite(): void
    {
        $this->expectException(TransformException::class);
        $this->expectExceptionMessageMatches('/EPIDEF/');

        new GlobalNames([
            $this->variable('EpiDef', 'EpiDef', Scope::Global),
            $this->variable('epidef', 'epidef', Scope::Global),
        ]);
    }

    public function testLocalsAndParametersHaveNoName(): void
    {
        $names = new GlobalNames([$this->variable('k', 'x', Scope::Local, 'f')]);

        $this->expectException(TransformException::class);

        $names->constantOf('k');
    }
}
