<?php

namespace PerryRylance\PhpDoom\Globals;

/**
 * Where everything that lives in emulated memory is, and what is there at the start.
 */
final readonly class DataImage
{
    /**
     * @param array<string, int> $addresses tier 3 variable key => its address
     * @param array<string, string> $values tier 1 and 2 variable key => its initial bytes, with every address resolved
     * @param string $image the bytes from the guard page up, to the end of the data
     * @param int $end first free address after the data
     * @param array<int, string> $chunks only the parts with something in them, by address (the rest of $image is zeros)
     * @param array<string, true> $functions the functions that data points at
     * @param array<string, int> $strings every string literal in the segment (from the data and from function bodies), and its address
     */
    public function __construct(
        public array $addresses,
        public array $values,
        public string $image,
        public int $end,
        public array $chunks,
        public array $functions,
        public array $strings = []
    ) {}
}
