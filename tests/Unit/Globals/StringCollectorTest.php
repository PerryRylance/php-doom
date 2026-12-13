<?php

namespace Tests\Unit\Globals;

use PerryRylance\PhpDoom\Globals\StringCollector;
use Tests\TestCase;

class StringCollectorTest extends TestCase
{
    public function testItFindsEveryStringLiteralOnceInAStableOrder(): void
    {
        $dir = sys_get_temp_dir() . '/phpdoom-strings-' . getmypid();
        mkdir("$dir/b", 0777, true);
        mkdir("$dir/a", 0777, true);

        $literal = fn(string $value) => ['kind' => 'StringLiteral', 'value' => $value];

        file_put_contents("$dir/b/two.json", json_encode(['kind' => 'FunctionDecl', 'inner' => [['kind' => 'CompoundStmt', 'inner' => [$literal('"shared"'), $literal('"second\\n"')]]]]));
        file_put_contents("$dir/a/one.json", json_encode(['kind' => 'FunctionDecl', 'inner' => [['kind' => 'CompoundStmt', 'inner' => [$literal('"first"'), $literal('"shared"')]]]]));

        try
        {
            $this->assertSame(['first', 'shared', "second\n"], (new StringCollector())->collect($dir));
        }
        finally
        {
            foreach (['b/two.json', 'a/one.json'] as $file)
                unlink("$dir/$file");

            rmdir("$dir/a");
            rmdir("$dir/b");
            rmdir($dir);
        }
    }
}
