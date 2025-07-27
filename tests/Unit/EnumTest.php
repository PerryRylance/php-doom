<?php

namespace Tests\Unit;

use PerryRylance\PhpDoom\Translators\Enum;
use Tests\TestCase;
use Tests\TranslationTestCase;

class EnumTest extends TranslationTestCase
{
    public function testEnum(): void
    {
        $this->evaluateTranslation('./tests/Assets/enum.json', new Enum);

        $expected = 0;

        foreach([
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
        ] as $name)
        {
            $this->assertDefined($name);
            $this->assertEquals($expected++, constant($name));
        }
    }

    // public function testThrowsTryingToTranslateNonEnum

    public function testBackedEnum(): void
    {
        $this->evaluateTranslation('./tests/Assets/backed-enum.json', new Enum);

        $this->assertDefined('VERSION');
        $this->assertEquals(110, constant('VERSION'));
    }
}
