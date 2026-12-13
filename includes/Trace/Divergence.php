<?php

namespace PerryRylance\PhpDoom\Trace;

/**
 * One place where two traces disagree.
 */
final readonly class Divergence
{
    /**
     * @param string $kind state, random, menu-random, frame or length
     */
    public function __construct(
        public string $kind,
        public int $tic,
        public string $message
    ) {}
}
