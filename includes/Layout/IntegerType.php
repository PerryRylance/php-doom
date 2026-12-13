<?php

namespace PerryRylance\PhpDoom\Layout;

use InvalidArgumentException;

final readonly class IntegerType extends FieldType
{
    public function __construct(public int $width, public bool $signed)
    {
        if (!in_array($width, [1, 2, 4, 8], true))
            throw new InvalidArgumentException("No integer is $width bytes wide");

        // NB: PHP's int is signed 64-bit
        if ($width === 8 && !$signed)
            throw new InvalidArgumentException('An unsigned 64-bit integer cannot be held in a PHP int');
    }

    public function toArray(): array
    {
        return ['kind' => 'int', 'width' => $this->width, 'signed' => $this->signed];
    }
}
