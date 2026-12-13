<?php

namespace PerryRylance\PhpDoom\Layout;

enum SpelledKind: string
{
    /** An integer, an enum, a char: anything that is a number of bytes holding a number */
    case Integer = 'integer';
    case Pointer = 'pointer';
    case Record = 'record';
}
