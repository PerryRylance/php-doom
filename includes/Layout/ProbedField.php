<?php

namespace PerryRylance\PhpDoom\Layout;

final readonly class ProbedField
{
    public function __construct(
        public string $name,
        public Spelled $spelled
    ) {}
}
