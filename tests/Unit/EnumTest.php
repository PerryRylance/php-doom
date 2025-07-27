<?php

namespace Tests\Unit;

use PerryRylance\PhpDoom\Translators\Enum;
use Tests\TestCase;
use Tests\TranslationTestCase;

class EnumTest extends TranslationTestCase
{
    protected function testPureEnum(string $jsonFile, array $items, ?string $path = '$'): void
    {
        $this->evaluateTranslation($jsonFile, new Enum, $path);

        $expected = 0;

        foreach($items as $name)
        {
            $this->assertDefined($name);
            $this->assertEquals($expected++, constant($name));
        }
    }

    public function testEnum(): void
    {
        $this->testPureEnum('./tests/Assets/enum.json', [
            'ML_LABEL',
            'ML_THINGS',
            'ML_LINEDEFS',
            'ML_SIDEDEFS',
            'ML_VERTEXES',
            'ML_SEGS',
            'ML_SSECTORS',
            'ML_NODES',
            'ML_SECTORS',
            'ML_REJECT',
            'ML_BLOCKMAP',
        ]);
    }

    // public function testThrowsTryingToTranslateNonEnum

    public function testBackedEnum(): void
    {
        $this->evaluateTranslation('./tests/Assets/backed-enum.json', new Enum);

        $this->assertDefined('VERSION');
        $this->assertEquals(110, constant('VERSION'));
    }

    public function testTypedefEnum(): void
    {
        $this->testPureEnum(
            './tests/Assets/typedef-enum.json', 
            [
                'ga_nothing',
                'ga_loadlevel',
                'ga_newgame',
                'ga_loadgame',
                'ga_savegame',
                'ga_playdemo',
                'ga_completed',
                'ga_victory',
                'ga_worlddone',
                'ga_screenshot'
            ],
            '$[0]'
        );
    }
}
