<?php

namespace PerryRylance\PhpDoom\Layout;

/**
 * A C file that, compiled, makes clang evaluate the layout of some records into enum constants.
 */
final readonly class Probe
{
    /**
     * @param list<ProbedRecord> $records
     */
    public function __construct(
        public string $name,
        public string $source,
        public array $records
    ) {}
}
