<?php

namespace PerryRylance\PhpDoom\Reduce;

use stdClass;

/**
 * What one translation unit reduces to, keyed by the declaration's stable identity.
 */
final class ReducedUnit
{
    /**
     * Every kept top-level declaration. Function definitions have no body here and variables
     * no initialiser: those are in $functions and $initialisers.
     *
     * @var array<string, stdClass>
     */
    public array $declarations = [];

    /**
     * Function definitions, complete with parameters and body.
     *
     * @var array<string, stdClass>
     */
    public array $functions = [];

    /**
     * Variables that have an initialiser, complete with it.
     *
     * @var array<string, stdClass>
     */
    public array $initialisers = [];

    /** @var array<string, ResolvedLocation> */
    public array $locations = [];
}
