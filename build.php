<?php

use PerryRylance\PhpDoom\Contexts\Enum;
use PerryRylance\PhpDoom\Contexts\Struct;

require_once 'vendor/autoload.php';

foreach([
    // new Enum,
    new Struct
] as $context)
    $context->process();
