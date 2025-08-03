<?php

use PerryRylance\PhpDoom\Contexts\Enum;

require_once 'vendor/autoload.php';

foreach([
    new Enum
] as $context)
    $context->process();
