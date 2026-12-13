<?php

namespace PerryRylance\PhpDoom\Globals;

use PerryRylance\PhpDoom\Index\Variable;

/**
 * The result of pairing the compiler's data symbols with the variables in the index.
 */
final readonly class GlobalMatch
{
    /**
     * @param array<string, GlobalData> $data variable key => its data
     * @param list<string> $unmatchedSymbols symbols the compiler made that no variable accounts for (an error)
     * @param list<Variable> $undefined variables the compiler made no storage for: declared `extern` and never defined, or an unused static
     */
    public function __construct(
        public array $data,
        public array $unmatchedSymbols,
        public array $undefined
    ) {}
}
