<?php

// The same report as wadreport.c, through the translated w_wad and z_zone running over emulated memory.
//
//     php tests/Fixtures/wad/wadreport.php path/to/doom.wad
//
// Needs `composer build` to have written build/php. Its own process because the translated code defines functions and
// constants in namespace Doom, which another test's fixtures would collide with.

use Doom\G;
use Doom\Image;
use Doom\Machine;
use PerryRylance\PhpDoom\Memory\Layout;

$root = dirname(__DIR__, 3);

require "$root/vendor/autoload.php";

foreach (['Structs', 'Enums', 'Image', 'Globals', 'c/z_zone', 'c/w_wad'] as $file)
    require "$root/build/php/$file.php";

$wad = $argv[1] ?? throw new RuntimeException('Usage: wadreport.php <wad>');

Machine::$echo = false;
Machine::boot(new Layout(Image::END - Image::START, 256 * 1024, Layout::ZONE + 2 * 1024 * 1024));
Image::load(Machine::$memory);

$memory = Machine::$memory;

$string = function (string $text) use ($memory): int
{
    $address = Doom\malloc(strlen($text) + 1);

    $memory->writeBytes($address, $text . "\0");

    return $address;
};

$out = '';
$say = function (string $line) use (&$out): void
{
    $out .= $line . "\n";
};

$files = Doom\malloc(8);
$memory->write32($files, $string($wad));
$memory->write32($files + 4, 0);

Doom\Z_Init();
$say('free ' . Doom\Z_FreeMemory());

Doom\W_InitMultipleFiles($files);

// NB: What the translated code printed (" adding ..."), in the order it came
$out .= Machine::$output;
Machine::$output = '';

$numlumps = $GLOBALS[G::NUMLUMPS];
$lumpinfo = $GLOBALS[G::LUMPINFO];

$say("lumps $numlumps");
$say('free ' . Doom\Z_FreeMemory());

foreach (['PLAYPAL', 'COLORMAP', 'E1M1', 'E1M9', 'DEMO1', 'TITLEPIC', 'playpal', 'Playpal', 'NOSUCHLUMP', 'S_END', 'F_START', 'THINGS'] as $name)
    $say("N $name " . Doom\W_CheckNumForName($string($name)));

$playpal = Doom\W_GetNumForName($string('PLAYPAL'));
$say("G $playpal " . Doom\W_LumpLength($playpal));

// lumpinfo_t: name[8], handle (8), position (12), size (16): 20 bytes
$hash = fn(int $address, int $length): string => hash('fnv1a32', $memory->readBytes($address, $length));

for ($i = 0; $i < $numlumps; $i++)
{
    $entry = $lumpinfo + $i * 20;
    $size = $memory->read32s($entry + 16);
    $position = $memory->read32s($entry + 12);
    $tag = $i % 97 === 0 && $size < 20000 ? 1 : 101;
    $data = Doom\W_CacheLumpNum($i, $tag);

    $name = $memory->readBytes($entry, 8);
    $name = explode("\0", $name, 2)[0];

    $say(sprintf('L %d %s %d %d %s', $i, $name, $position, $size, $hash($data, Doom\W_LumpLength($i))));

    if ($i % 100 === 0)
        $say('free ' . Doom\Z_FreeMemory());
}

Doom\Z_CheckHeap();
$say('free ' . Doom\Z_FreeMemory());

for ($i = 0; $i < $numlumps; $i += 7)
    $say(sprintf('R %d %s', $i, $hash(Doom\W_CacheLumpNum($i, 101), Doom\W_LumpLength($i))));

Doom\Z_FreeTags(101, 101);
$say('free ' . Doom\Z_FreeMemory());

echo $out;
