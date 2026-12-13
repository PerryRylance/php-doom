<?php

namespace PerryRylance\PhpDoom\Layout;

/**
 * What a field's C type turned out to be, from how it is spelled alone: what is at the bottom of it, and
 * how many of it there are. Not yet how big it is or whether it is signed, which only clang can say.
 */
final readonly class Spelled
{
    /**
     * @param list<int> $dims outermost first, empty if it isn't an array
     */
    public function __construct(
        public SpelledKind $kind,
        public array $dims,
        public ?string $recordId = null
    ) {}

    /**
     * How many of the thing at the bottom there are.
     */
    public function count(): int
    {
        return $this->dims === [] ? 1 : (int) array_product($this->dims);
    }
}
