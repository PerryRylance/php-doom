<?php

namespace PerryRylance\PhpDoom\Reduce;

final class ReductionReport
{
    public int $translationUnits = 0;
    public int $declarationsSeen = 0;
    public int $declarations = 0;
    public int $functions = 0;
    public int $initialisers = 0;
    public int $bytes = 0;
    public int $peakMemory = 0;

    /**
     * Declarations that were not identical when seen from different translation units.
     *
     * @var array<string, int> identity => number of times it differed
     */
    public array $variants = [];
}
