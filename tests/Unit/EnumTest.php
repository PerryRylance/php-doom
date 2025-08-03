<?php

namespace Tests\Unit;

use PerryRylance\PhpDoom\Translators\Enum;
use Tests\TestCase;
use Tests\TranslationTestCase;

class EnumTest extends TranslationTestCase
{
    protected function assertPureEnum(string $jsonFile, array $items, ?string $path = '$'): void
    {
        $this->evaluateTranslation($jsonFile, new Enum, $path);

        $expected = 0;

        foreach($items as $name)
        {
            $this->assertDefined($name);
            $this->assertEquals($expected++, constant($name));
        }
    }

    protected function assertBackedEnum(string $jsonFile, array $items, ?string $path = '$'): void
    {
        $this->evaluateTranslation($jsonFile, new Enum, $path);

        foreach($items as $key => $value)
        {
            $this->assertDefined($key);
            $this->assertEquals($value, constant($key));
        }
    }

    public function testEnum(): void
    {
        $this->assertPureEnum('./tests/Fixtures/enum.json', [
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
        $this->assertBackedEnum('./tests/Fixtures/backed-enum.json', [
            'VERSION' => 110
        ]);
    }

    public function testTypedefEnum(): void
    {
        $this->assertPureEnum(
            './tests/Fixtures/typedef-enum.json', 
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

    public function testBackedTypedefEnum(): void
    {
        $this->assertBackedEnum(
            './tests/Fixtures/backed-typedef-enum.json',
            [
                'BT_ATTACK' => 1,
                'BT_USE' => 2,
                'BT_SPECIAL' => 128,
                'BT_SPECIALMASK' => 3,
                'BT_CHANGE' => 4,
                'BT_WEAPONMASK' => (8 + 16 + 32),
                'BT_WEAPONSHIFT' => 3,
                'BTS_PAUSE' => 1,
                'BTS_SAVEGAME' => 2,
                'BTS_SAVEMASK' => (4 + 8 + 16),
                'BTS_SAVESHIFT' => 2
            ],
            '$[0]'
        );
    }
}
