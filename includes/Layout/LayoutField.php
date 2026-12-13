<?php

namespace PerryRylance\PhpDoom\Layout;

final readonly class LayoutField
{
    public function __construct(
        public string $name,
        public int $offset,
        public int $size,
        public FieldType $type
    ) {}
}
