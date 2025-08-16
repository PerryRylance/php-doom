<?php

namespace PerryRylance\PhpDoom;

class Log
{
    public static function info(string $message): void
    {
        if (class_exists(\PHPUnit\Framework\TestCase::class))
            return;

        echo $message . PHP_EOL;
    }
}
