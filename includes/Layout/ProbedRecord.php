<?php

namespace PerryRylance\PhpDoom\Layout;

final readonly class ProbedRecord
{
    /**
     * @param list<ProbedField> $fields
     */
    public function __construct(
        public int $index,
        public string $id,
        public string $type,
        public bool $isUnion,
        public array $fields
    ) {}
}
