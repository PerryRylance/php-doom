<?php

namespace Tests\Unit\Struct;

use PerryRylance\PhpDoom\Layout\Layouter;
use PerryRylance\PhpDoom\Layout\Layouts;
use PerryRylance\PhpDoom\Reduce\Reducer;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Tests\TestCase;

/**
 * The layouts of the fixture structs, as the real pipeline produces them (reduce, then ask clang).
 */
abstract class StructTestCase extends TestCase
{
    protected const ROOT = 'tests/Fixtures/layout/';

    /** @var list<string> */
    private static array $directories = [];

    private static ?Layouts $layouts = null;

    public static function tearDownAfterClass(): void
    {
        foreach (self::$directories as $directory)
            self::remove($directory);

        self::$directories = [];
        self::$layouts = null;
    }

    private static function remove(string $directory): void
    {
        if (!is_dir($directory))
            return;

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($directory, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );

        foreach ($iterator as $entry)
            if ($entry instanceof SplFileInfo)
                $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());

        rmdir($directory);
    }

    protected static function layouts(): Layouts
    {
        if (self::$layouts !== null)
            return self::$layouts;

        $index = sys_get_temp_dir() . '/phpdoom-struct-' . bin2hex(random_bytes(6));
        $probes = $index . '-probes';

        self::$directories []= $index;
        self::$directories []= $probes;

        (new Reducer([self::ROOT]))->run(self::ROOT . '*.ast.json', $index);
        (new Layouter(self::clangArguments(), 'clang-18'))->run($index, $probes);

        return self::$layouts = Layouts::load("$index/layouts.json");
    }

    /**
     * Digs into a decoded struct: at($value, 'nested', 'named', 'y').
     *
     * @param array<mixed> $value
     */
    protected function at(array $value, string|int ...$path): mixed
    {
        foreach ($path as $key)
        {
            $this->assertIsArray($value, 'on the way to ' . implode('.', array_map(strval(...), $path)));
            $this->assertArrayHasKey($key, $value);

            $value = $value[$key];
        }

        return $value;
    }

    /**
     * @return list<string>
     */
    protected static function clangArguments(): array
    {
        return ['--target=i386-linux-gnu', '-w'];
    }
}
