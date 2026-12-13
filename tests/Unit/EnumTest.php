<?php

namespace Tests\Unit;

use PerryRylance\PhpDoom\Scanners\Enum as EnumScanner;
use PerryRylance\PhpDoom\Translators\Enum;
use Tests\TestCase;
use Tests\TranslationTestCase;

class EnumTest extends TranslationTestCase
{
    private function assertDefined(string $name): void
    {
        $this->assertTrue(defined($name));
    }

    private function assertPureEnum(string $jsonFile, array $items, ?string $path = '$.inner[0]'): void
    {
        $this->evaluateTranslation($jsonFile, new Enum, $path);

        $expected = 0;

        foreach($items as $name)
        {
            $this->assertDefined($name);
            $this->assertEquals($expected++, constant($name));
        }
    }

    private function assertBackedEnum(string $jsonFile, array $items, ?string $path = '$.inner[0]'): void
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
            ]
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
            ]
        );
    }

    public function testImplicitValuesContinueFromExplicitInitialisers(): void
    {
        // enum { TST_A = 5, TST_B, TST_C, TST_D = 20, TST_E, TST_F = -3, TST_G }
        $this->assertBackedEnum(
            './tests/Fixtures/enum-continuation.json',
            [
                'TST_A' => 5,
                'TST_B' => 6,
                'TST_C' => 7,
                'TST_D' => 20,
                'TST_E' => 21,
                'TST_F' => -3,
                'TST_G' => -2
            ]
        );
    }

    public function testScanner(): void
    {
        $this->assertExclusivelyScansPath(
            "$['inner'][0]",
            new EnumScanner,
            './tests/Fixtures/typedef-enum.json'
        );
    }
}
