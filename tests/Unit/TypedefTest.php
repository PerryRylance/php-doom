<?php

namespace Tests\Unit;

use PerryRylance\PhpDoom\Translators\Typedef;
use ReflectionClass;
use ReflectionProperty;
use Tests\TranslationTestCase;

class TypedefTest extends TranslationTestCase
{
    public function testFlatStruct(): void
    {
        $class = 'fpoint_t';

        $this->evaluateTranslation('./tests/Fixtures/typedef-struct-flat.json', new Typedef, '$.inner[1]');

        $this->assertTrue(class_exists($class));

        $properties = (new ReflectionClass($class))->getProperties();

        $names = array_map(fn(ReflectionProperty $property) => $property->getName(), $properties);

        $this->assertEquals(['x', 'y'], $names);

        $types = array_map(fn(ReflectionProperty $property) => $property->getType(), $properties);

        $this->assertEquals(['int', 'int'], $types);

        foreach($properties as $property)
            $this->assertTrue($property->isPublic());
    }

    public function assertNestedStruct(): void
    {
        $this->fail('Not yet implemented');
    }
}
