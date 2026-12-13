<?php

namespace PerryRylance\PhpDoom\Layout;

/**
 * The size, alignment and field offsets of one struct or union, as clang lays it out for the target.
 */
final readonly class Layout
{
    /**
     * @param string $type how C names it, e.g. `struct foo_s`, `foo_t`, or for something nested `__typeof__(((foo_t *) 0)->bar)`
     * @param list<LayoutField> $fields in declaration order
     */
    public function __construct(
        public string $id,
        public string $type,
        public bool $isUnion,
        public int $size,
        public int $align,
        public array $fields
    ) {}
}
