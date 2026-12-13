<?php

namespace PerryRylance\PhpDoom\Layout;

final readonly class RecordType extends FieldType
{
    /**
     * @param string $id the stable identity of the struct or union, which is the key of its Layout
     */
    public function __construct(public string $id) {}

    public function toArray(): array
    {
        return ['kind' => 'record', 'id' => $this->id];
    }
}
