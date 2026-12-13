<?php

use PerryRylance\PhpDoom\Emit\EnumEmitter;
use PerryRylance\PhpDoom\Emit\StructEmitter;
use PerryRylance\PhpDoom\Enum\Enumerations;
use PerryRylance\PhpDoom\Exceptions\TransformException;
use PerryRylance\PhpDoom\Layout\Layouts;
use PerryRylance\PhpDoom\Log;

require_once 'vendor/autoload.php';

$layouts = Layouts::load('build/index/layouts.json');

if (!is_dir('build/php') && !mkdir('build/php', 0777, true))
    throw new TransformException("Couldn't make build/php");

$source = (new StructEmitter($layouts))->emit();

if (file_put_contents('build/php/Structs.php', $source) === false)
    throw new TransformException("Couldn't write build/php/Structs.php");

$enums = (new EnumEmitter(Enumerations::load('build/index/enums.json')))->emit();

if (file_put_contents('build/php/Enums.php', $enums) === false)
    throw new TransformException("Couldn't write build/php/Enums.php");

Log::info(sprintf('Emitted %d structs and unions to build/php/Structs.php (%d bytes)', count($layouts->all()), strlen($source)));
Log::info(sprintf('Emitted enumerators to build/php/Enums.php (%d bytes)', strlen($enums)));
