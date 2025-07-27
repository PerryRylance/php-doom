<?php

namespace Tests\Unit;

use Remorhaz\JSON\Data\Value\DecodedJson;
use PerryRylance\PhpDoom\Translators\Enum;
use Tests\TestCase;

class EnumTest extends TestCase
{
    public function testEnum(): void
    {
        $data = file_get_contents('./tests/Assets/enum.json');
        $json = json_decode($data);

        $factory = DecodedJson\NodeValueFactory::create();
        $document = $factory->createValue($json);

        $translator = new Enum();
        $php = $translator->translate($document, '$');

        eval($php);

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
            $this->assertTrue(defined($name));
            $this->assertEquals($expected++, constant($name));
        }
    }

    // public function testThrowsTryingToTranslateNonEnum
}
