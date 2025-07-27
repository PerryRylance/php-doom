<?php

namespace PerryRylance\PhpDoom\Scanners;

use PerryRylance\PhpDoom\Clang;

class Enum extends Scanner
{
    protected function getQuery(): string
    {
        return $this->whereKind(Clang::ENUM_DECL);
    }
}
