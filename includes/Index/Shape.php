<?php

namespace PerryRylance\PhpDoom\Index;

enum Shape: string
{
    /** An integer, enum, pointer or function pointer */
    case Scalar = 'scalar';
    case ArrayOfScalars = 'array-of-scalars';
    case ArrayOfRecords = 'array-of-records';
    case Record = 'record';
}
