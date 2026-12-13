<?php

namespace PerryRylance\PhpDoom\Index;

final class IndexReport
{
    /** @var array<string, Variable> key => variable */
    public array $variables = [];

    /** @var array<int, int> tier => how many variables */
    public array $tiers = [1 => 0, 2 => 0, 3 => 0];

    public int $functions = 0;
    public int $initialisers = 0;
    public int $peakMemory = 0;
}
