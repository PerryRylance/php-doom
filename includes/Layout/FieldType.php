<?php

namespace PerryRylance\PhpDoom\Layout;

use InvalidArgumentException;

/**
 * What a field holds, as far as reading and writing it goes. Sizes and offsets are in Layout, not here.
 */
abstract readonly class FieldType
{
    /**
     * @return array<string, mixed>
     */
    abstract public function toArray(): array;

    /**
     * @param array<mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $kind = $data['kind'] ?? null;

        switch ($kind)
        {
            case 'int':
                $width = $data['width'] ?? null;
                $signed = $data['signed'] ?? null;

                if (!is_int($width) || !is_bool($signed))
                    throw new InvalidArgumentException('An int type needs an integer width and a boolean signed');

                return new IntegerType($width, $signed);

            case 'pointer':
                return new PointerType();

            case 'record':
                $id = $data['id'] ?? null;

                if (!is_string($id))
                    throw new InvalidArgumentException('A record type needs an id');

                return new RecordType($id);

            case 'array':
                $count = $data['count'] ?? null;
                $of = $data['of'] ?? null;

                if (!is_int($count) || !is_array($of))
                    throw new InvalidArgumentException('An array type needs a count and an element type');

                return new ArrayType(self::fromArray($of), $count);
        }

        throw new InvalidArgumentException('Unknown field type kind ' . (is_string($kind) ? $kind : gettype($kind)));
    }
}
