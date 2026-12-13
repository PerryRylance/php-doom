<?php

namespace Tests\Unit\Layout;

use InvalidArgumentException;
use PerryRylance\PhpDoom\Layout\ArrayType;
use PerryRylance\PhpDoom\Layout\FieldType;
use PerryRylance\PhpDoom\Layout\IntegerType;
use PerryRylance\PhpDoom\Layout\PointerType;
use PerryRylance\PhpDoom\Layout\RecordType;
use Tests\TestCase;

class FieldTypeTest extends TestCase
{
    /**
     * @return list<FieldType>
     */
    private function samples(): array
    {
        return [
            new IntegerType(1, true),
            new IntegerType(2, false),
            new IntegerType(4, true),
            new IntegerType(8, true),
            new PointerType(),
            new RecordType('a.h:1:RecordDecl:s'),
            new ArrayType(new IntegerType(4, false), 8),
            new ArrayType(new ArrayType(new RecordType('x'), 3), 2),
        ];
    }

    public function testEveryTypeSurvivesJson(): void
    {
        foreach ($this->samples() as $type)
        {
            $json = json_encode($type->toArray(), JSON_THROW_ON_ERROR);
            $decoded = json_decode($json, true, 16, JSON_THROW_ON_ERROR);

            $this->assertIsArray($decoded);
            $this->assertEquals($type, FieldType::fromArray($decoded), $json);
        }
    }

    public function testTheJsonIsReadable(): void
    {
        $this->assertSame(['kind' => 'int', 'width' => 4, 'signed' => false], (new IntegerType(4, false))->toArray());
        $this->assertSame(['kind' => 'pointer'], (new PointerType())->toArray());
        $this->assertSame(['kind' => 'array', 'count' => 3, 'of' => ['kind' => 'pointer']], (new ArrayType(new PointerType(), 3))->toArray());
    }

    public function testAnIntegerWidthMustBeOneThatExists(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new IntegerType(3, true);
    }

    public function testAnUnsignedEightByteIntegerCannotBeHeldInAPhpInt(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new IntegerType(8, false);
    }

    public function testAnArrayNeedsAtLeastOneElement(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new ArrayType(new PointerType(), 0);
    }

    public function testAnUnknownKindIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        FieldType::fromArray(['kind' => 'float']);
    }

    public function testPointersAreFourBytes(): void
    {
        $this->assertSame(4, (new PointerType())->size());
    }
}
