<?php

namespace PerryRylance\PhpDoom\Translate;

enum TypeKind: string
{
    case Int = 'int';
    case Float = 'float';
    case Pointer = 'pointer';
    case Void = 'void';
    case Record = 'record';
    case Array = 'array';
    case Function = 'function';
}
