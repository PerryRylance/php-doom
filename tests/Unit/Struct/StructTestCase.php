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

    private static ?string $index = null;

    public static function tearDownAfterClass(): void
    {
        foreach (self::$directories as $directory)
            self::remove($directory);

        self::$directories = [];
        self::$layouts = null;
        self::$index = null;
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

    /**
     * The reduced index of the fixtures, in a directory of its own that is removed afterwards.
     */
    protected static function index(): string
    {
        if (self::$index !== null)
            return self::$index;

        $index = sys_get_temp_dir() . '/phpdoom-struct-' . bin2hex(random_bytes(6));

        self::$directories []= $index;

        (new Reducer([self::ROOT]))->run(self::ROOT . '*.ast.json', $index);

        return self::$index = $index;
    }

    /**
     * Where probes for this fixture index go, a directory of its own that is removed afterwards.
     */
    protected static function probes(string $name): string
    {
        $probes = self::index() . "-$name";

        self::$directories []= $probes;

        return $probes;
    }

    protected static function layouts(): Layouts
    {
        if (self::$layouts !== null)
            return self::$layouts;

        $index = self::index();

        (new Layouter(self::clangArguments(), 'clang-18'))->run($index, self::probes('layout'));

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
