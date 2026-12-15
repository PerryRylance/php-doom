<?php

namespace Tests\Unit\Runtime;

use Doom\Iwad;
use Tests\TestCase;

/**
 * The shareware IWAD the image falls back to: that the Dockerfile fetched it, that it is the right one, and that the script that
 * fetches it takes nothing else.
 *
 * The hashes here are the published ones (libretro-database's DOOM.dat, "Doom (v1.9) (Demo)"), written out again so that the script's
 * aren't what checks the script.
 */
class SharewareTest extends TestCase
{
    private const int SIZE = 4196020;
    private const string MD5 = 'f0cefca49926d00903cf57551d901abe';
    private const string SHA1 = '5b2e249b9c5133ec987b3ea77596381dc0d6bc1d';

    /** v1.8's file is the same size as this one's, with this hash */
    private const string MD5_OF_V18 = '5f4eb849b1af12887dec04a2a12e5e62';

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->dir = sys_get_temp_dir() . '/shareware-test-' . getmypid() . '-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        foreach (glob("$this->dir/{,out/}*", GLOB_BRACE) ?: [] as $file)
            is_file($file) && unlink($file);

        @rmdir("$this->dir/out");
        @rmdir($this->dir);

        parent::tearDown();
    }

    private static function root(): string
    {
        return dirname(__DIR__, 3);
    }

    /**
     * @return array{int, string} the exit code, and what it said
     */
    private function fetch(string $from): array
    {
        $command = 'SHAREWARE_URL=' . escapeshellarg($from) . ' bash ' . escapeshellarg(self::root() . '/scripts/fetch-shareware.sh')
            . ' ' . escapeshellarg("$this->dir/out") . ' 2>&1';

        exec($command, $output, $code);

        return [$code, implode("\n", $output)];
    }

    public function testTheImageHasTheV19SharewareIwad(): void
    {
        $path = self::root() . '/' . Iwad::SHAREWARE;

        $this->assertFileExists($path, 'the Dockerfile fetches it (scripts/fetch-shareware.sh): was the image built?');
        $this->assertSame(self::SIZE, filesize($path));
        $this->assertSame(self::MD5, md5_file($path));
        $this->assertSame(self::SHA1, sha1_file($path));
        $this->assertNotSame(self::MD5_OF_V18, md5_file($path));
    }

    public function testItIsTheIwadItClaimsToBeAndItsDemosAreOnesTheGamePlays(): void
    {
        $file = fopen(self::root() . '/' . Iwad::SHAREWARE, 'rb');
        $this->assertNotFalse($file);

        $header = unpack('a4magic/Vcount/Voffset', (string) fread($file, 12));
        $this->assertIsArray($header);
        $this->assertSame('IWAD', $header['magic']);
        $this->assertIsInt($header['count']);
        $this->assertIsInt($header['offset']);

        fseek($file, $header['offset']);
        $versions = [];

        for ($i = 0; $i < $header['count']; $i++)
        {
            $entry = unpack('Vposition/Vsize/a8name', (string) fread($file, 16));
            $this->assertIsArray($entry);
            $this->assertIsString($entry['name']);
            $this->assertIsInt($entry['position']);

            $name = rtrim($entry['name'], "\0");

            if (preg_match('/^DEMO\d$/', $name) === 1)
            {
                $at = ftell($file);
                $this->assertIsInt($at);

                fseek($file, $entry['position']);
                $versions[$name] = ord((string) fread($file, 1));
                fseek($file, $at);
            }
        }

        // NB: The game is v1.9's (VERSION 109) and turns down demos of any other
        $this->assertSame(['DEMO1' => 109, 'DEMO2' => 109, 'DEMO3' => 109], $versions);
    }

    public function testTheScriptInstallsTheFileItWasGivenWhenItIsTheRightOne(): void
    {
        [$code, $said] = $this->fetch('file://' . self::root() . '/' . Iwad::SHAREWARE);

        $this->assertSame(0, $code, $said);
        $this->assertSame(self::MD5, md5_file("$this->dir/out/doom1.wad"));
    }

    public function testTheScriptTakesNothingThatIsTheWrongSize(): void
    {
        file_put_contents("$this->dir/short.wad", str_repeat('x', 1000));

        [$code, $said] = $this->fetch("file://$this->dir/short.wad");

        $this->assertSame(1, $code);
        $this->assertStringContainsString('is 1000 bytes, not ' . self::SIZE, $said);
        $this->assertFileDoesNotExist("$this->dir/out/doom1.wad");
    }

    public function testTheScriptTakesNothingOfTheRightSizeThatIsNotTheFile(): void
    {
        // NB: v1.8's is this size too, so the size alone doesn't say. Any file of the size stands in for it here
        file_put_contents("$this->dir/other.wad", str_repeat('x', self::SIZE));

        [$code, $said] = $this->fetch("file://$this->dir/other.wad");

        $this->assertSame(1, $code);
        $this->assertStringContainsString('not the Doom v1.9 shareware IWAD', $said);
        $this->assertFileDoesNotExist("$this->dir/out/doom1.wad");
    }

    public function testTheScriptDoesNotReplaceAGoodFileWithABadOne(): void
    {
        $good = self::root() . '/' . Iwad::SHAREWARE;
        $this->assertSame(0, $this->fetch("file://$good")[0]);

        file_put_contents("$this->dir/bad.wad", str_repeat('x', self::SIZE));
        [$code] = $this->fetch("file://$this->dir/bad.wad");

        $this->assertSame(1, $code);
        $this->assertSame(self::MD5, md5_file("$this->dir/out/doom1.wad"));
    }

    public function testTheScriptFailsWhenThereIsNothingToDownload(): void
    {
        [$code, $said] = $this->fetch("file://$this->dir/missing.wad");

        $this->assertSame(1, $code);
        $this->assertStringContainsString("couldn't download", $said);
        $this->assertFileDoesNotExist("$this->dir/out/doom1.wad");
    }
}
