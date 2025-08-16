<?php

namespace Tests\Unit;

use PerryRylance\PhpDoom\Scanners\Struct as StructScanner;
use PerryRylance\PhpDoom\Translators\Struct as StructTranslator;
use PerryRylance\PhpDoom\Contexts\Struct as StructContext;
use PHPUnit\Framework\Attributes\Depends;
use ReflectionClass;
use ReflectionProperty;
use Tests\TranslationTestCase;

class StructTest extends TranslationTestCase
{
    private function assertClassExists(string $name): void
    {
        $this->assertTrue(class_exists($name));
    }

    private function assertMappedReflectionPropertiesEquals(array $expected, string $class, string $method): void
    {
        $properties = (new ReflectionClass($class))->getProperties();
        $values = array_map(fn(ReflectionProperty $property) => $property->{$method}(), $properties);

        $this->assertEquals($expected, $values);
    }

    private function assertPropertyNames(array $expected, string $class): void
    {
        $this->assertMappedReflectionPropertiesEquals($expected, $class, 'getName');
    }

    private function assertPropertyTypes(array $expected, string $class): void
    {
        $this->assertMappedReflectionPropertiesEquals($expected, $class, 'getType');
    }

    private function assertAllPropertiesPublic(string $class): void
    {
        $properties = (new ReflectionClass($class))->getProperties();

        foreach($properties as $property)
            $this->assertTrue($property->isPublic());
    }

    public function testFlatStruct(): void
    {
        $class = 'fpoint_t';

        $this->evaluateTranslation('./tests/Fixtures/typedef-struct-flat.json', new StructTranslator, '$.inner[1]');

        $this->assertClassExists($class);

        $this->assertPropertyNames(['x', 'y'], $class);
        $this->assertPropertyTypes(['int', 'int'], $class);

        $this->assertAllPropertiesPublic($class);
    }

    #[Depends('testFlatStruct')]
    public function testNestedStruct(): void
    {
        $class = 'fline_t';

        $this->evaluateTranslation('./tests/Fixtures/typedef-struct-nested.json', new StructTranslator, '$.inner[3]');

        $this->assertClassExists($class);

        $this->assertPropertyNames(['a', 'b'], $class);
        $this->assertPropertyTypes(['fpoint_t', 'fpoint_t'], $class);

        $this->assertAllPropertiesPublic($class);
    }

    public function testScanner(): void
    {
        $this->assertExclusivelyScansPath(
            "$['inner'][1]",
            new StructScanner,
            './tests/Fixtures/typedef-struct-flat.json'
        );
    }

    public function testContextDependencyGraph(): void
    {
        $destination = tempnam(sys_get_temp_dir(), 'temp');

        $context = new StructContext(
            $destination,
            './tests/Fixtures/typedef-struct-nested-disordered.json'
        );

        $context->process();

        $contents = file_get_contents($destination);

        if(!preg_match('/^class fpoint_t$/m', $contents, $m, PREG_OFFSET_CAPTURE))
            $this->fail('Failed to find fpoint_t declaration');

        $fPointTOffset = $m[0][1];

        if(!preg_match('/^class fline_t$/m', $contents, $m, PREG_OFFSET_CAPTURE))
            $this->fail('Failed to find fline_t declaration');

        $fLineTOffset = $m[0][1];

        $this->assertTrue($fLineTOffset > $fPointTOffset);
    }
}
