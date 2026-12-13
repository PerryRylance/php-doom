<?php

namespace PerryRylance\PhpDoom\Index;

enum Scope: string
{
    /** External linkage: one variable across the whole program, whichever file declares it */
    case Global = 'global';

    /** `static` at file scope: one per file */
    case FileStatic = 'file-static';

    /** `static` inside a function: lives like a global, named like a local */
    case StaticLocal = 'static-local';

    case Local = 'local';
    case Parameter = 'parameter';
}
