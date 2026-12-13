<?php

namespace PerryRylance\PhpDoom\Enum;

final readonly class Enumerator
{
    public function __construct(public string $name, public int $value) {}
}
