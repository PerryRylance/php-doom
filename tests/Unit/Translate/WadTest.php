<?php

namespace Tests\Unit\Translate;

use Tests\TestCase;

/**
 * Reads a real WAD through Doom's own w_wad.c and z_zone.c, natively (i386) and as translated PHP over emulated memory, and
 * compares what both report: the lump directory, a hash of every lump read through the zone, and the zone's free memory as
 * it fills, purges and refills (tests/Fixtures/wad/).
 *
 * Skipped without a WAD (DOOM.WAD in the project root, or $DOOM_WAD) and without `composer build`'s output.
 */
class WadTest extends TestCase
{
    private static function root(): string
    {
        return dirname(__DIR__, 3);
    }

    private static function wad(): ?string
    {
        $path = getenv('DOOM_WAD') ?: self::root() . '/DOOM.WAD';

        return is_file($path) ? $path : null;
    }

    /**
     * @param list<string> $command
     */
    private function execute(array $command): string
    {
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, self::root());

        $this->assertIsResource($process);

        $output = (string) stream_get_contents($pipes[1]);
        $errors = (string) stream_get_contents($pipes[2]);
        $code = proc_close($process);

        $this->assertSame(0, $code, implode(' ', $command) . " failed:\n$output\n$errors");

        return $output;
    }

    public function testTheTranslatedZoneAndWadReadAWadLikeTheOriginal(): void
    {
        $wad = self::wad();
        $root = self::root();

        if ($wad === null)
            $this->markTestSkipped('No WAD: put DOOM.WAD in the project root');

        foreach (['Image', 'Globals', 'c/w_wad', 'c/z_zone'] as $file)
            if (!is_file("$root/build/php/$file.php"))
                $this->markTestSkipped("build/php/$file.php is missing: run composer build");

        $flags = array_values(array_filter(explode("\n", $this->execute(['bash', 'scripts/clang-flags.sh']))));
        $binary = tempnam(sys_get_temp_dir(), 'wadreport') ?: $this->fail('No temp file');
        $source = "$root/external/doom/linuxdoom-1.10";

        try
        {
            $this->execute([getenv('CLANG') ?: 'clang', ...$flags, '-m32', '-fuse-ld=bfd', '-w', '-O0', '-fwrapv', '-fno-strict-aliasing', '-fno-common', "-I$source", "$root/tests/Fixtures/wad/wadreport.c", "$source/w_wad.c", "$source/z_zone.c", '-o', $binary]);

            $native = $this->execute([$binary, $wad]);
        }
        finally
        {
            @unlink($binary);
        }

        $php = $this->execute([PHP_BINARY, '-d', 'memory_limit=1G', "$root/tests/Fixtures/wad/wadreport.php", $wad]);

        $this->assertStringContainsString("\nlumps ", $native);

        $expected = explode("\n", $native);
        $actual = explode("\n", $php);

        foreach ($expected as $i => $line)
            $this->assertSame($line, $actual[$i] ?? '(missing)', 'line ' . ($i + 1) . ': native on the left, PHP on the right');

        $this->assertCount(count($expected), $actual);
    }
}
