<?php

namespace PerryRylance\PhpDoom\Scanners;

class Struct extends Scanner
{
    protected function getQuery(): string
    {
        return "$.inner[?(@.type.qualType =~ /^struct /)]";
    }
}
