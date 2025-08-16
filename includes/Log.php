<?php

namespace PerryRylance\PhpDoom;

class Log
{
    public static function info(string $message): void
    {
        if(defined('PHPDOOM_TEST_SUITE_RUNNING'))
            return;

        echo $message . PHP_EOL;
    }
}
