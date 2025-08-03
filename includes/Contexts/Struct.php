<?php

namespace PerryRylance\PhpDoom\Contexts;

use LogicException;

class Struct extends Context
{
    public function __construct()
    {
        parent::__construct(
            // new Typedef
        );
    }

    protected function transform(): string
    {
        // TODO: Need to build up a dependency graph in the context
        throw new LogicException('NYI');
    }

}
