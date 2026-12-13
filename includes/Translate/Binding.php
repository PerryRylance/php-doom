<?php

namespace PerryRylance\PhpDoom\Translate;

/**
 * Where a variable that isn't a local lives, as the code that reaches it.
 */
final readonly class Binding
{
    /**
     * @param string $code PHP that is both its value and an assignable place: `$GLOBALS[G::X]` (an array, for a tier 2 array)
     * @param int $tier 1 a plain scalar, 2 a plain array, 3 in emulated memory
     * @param string|null $address for tier 3, the constant that is its address
     */
    public function __construct(public string $code, public int $tier, public CType $type, public ?string $address = null) {}
}
