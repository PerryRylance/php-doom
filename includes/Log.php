<?php

namespace PerryRylance\PhpDoom;

class Log
{
    public static function info(string $message): void
    {
        echo $message . PHP_EOL;
    }
}
