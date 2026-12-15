<?php

namespace Tests\Unit\Runtime;

use Doom\Iwad;
use Tests\TestCase;

/**
 * Which IWAD the game plays, and what it is called to the game.
 */
class IwadTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        parent::setUp();

        $this->root = sys_get_temp_dir() . '/iwad-test-' . getmypid() . '-' . bin2hex(random_bytes(4));
        mkdir($this->root . '/shareware', 0777, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->root . '/{,shareware/}*', GLOB_BRACE) ?: [] as $file)
            is_file($file) && unlink($file);

        @rmdir($this->root . '/shareware');
        @rmdir($this->root);

        parent::tearDown();
    }

    private function put(string $relative): string
    {
        file_put_contents("$this->root/$relative", 'IWAD');

        return (string) realpath("$this->root/$relative");
    }

    public function testAMountedDoomWadIsTheUltimateDoom(): void
    {
        $wad = $this->put('DOOM.WAD');
        $this->put(Iwad::SHAREWARE);

        $this->assertSame(['path' => $wad, 'name' => 'doomu.wad'], Iwad::choose($this->root, null));
    }

    public function testWithNoDoomWadItFallsBackToTheSharewareOneAndIsCalledWhatTheGameKnowsItBy(): void
    {
        $shareware = $this->put(Iwad::SHAREWARE);

        $this->assertSame(['path' => $shareware, 'name' => 'doom1.wad'], Iwad::choose($this->root, null));
        $this->assertSame(['path' => $shareware, 'name' => 'doom1.wad'], Iwad::choose($this->root, ''));
    }

    public function testAWadNamedExplicitlyWins(): void
    {
        $this->put('DOOM.WAD');
        $other = $this->put('other.wad');

        $this->assertSame(['path' => $other, 'name' => 'doomu.wad'], Iwad::choose($this->root, $other));
    }

    public function testAnExplicitSharewareWadIsKnownByItsName(): void
    {
        $this->put('DOOM.WAD');
        $shareware = $this->put(Iwad::SHAREWARE);

        $this->assertSame(['path' => $shareware, 'name' => 'doom1.wad'], Iwad::choose($this->root, $shareware));
    }

    public function testAWadNamedExplicitlyThatIsMissingIsAnErrorAndNotAReasonToPlayAnother(): void
    {
        $this->put(Iwad::SHAREWARE);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('No WAD at ' . $this->root . '/nope.wad');

        Iwad::choose($this->root, "$this->root/nope.wad");
    }

    public function testWithNoneAtAllItSaysWhatToDo(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('mount your DOOM.WAD');

        Iwad::choose($this->root, null);
    }
}
