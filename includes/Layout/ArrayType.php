<?php

namespace PerryRylance\PhpDoom\Layout;

use InvalidArgumentException;

/**
 * A C array. A multi-dimensional one is an array of arrays.
 */
final readonly class ArrayType extends FieldType
{
    public function __construct(public FieldType $element, public int $count)
    {
        if ($count < 1)
            throw new InvalidArgumentException("An array has at least one element, not $count");
    }

    public function toArray(): array
    {
        return ['kind' => 'array', 'count' => $this->count, 'of' => $this->element->toArray()];
    }
}
