<?php

namespace PerryRylance\PhpDoom\Layout;

/**
 * A pointer, or a function pointer: on the target both are an unsigned 4-byte address (or table index).
 */
final readonly class PointerType extends FieldType
{
    public const SIZE = 4;

    public function size(): int
    {
        return self::SIZE;
    }

    public function toArray(): array
    {
        return ['kind' => 'pointer'];
    }
}
