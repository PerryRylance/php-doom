<?php

namespace Doom;

/**
 * Which IWAD the game plays: the one named by `WAD=`, else the DOOM.WAD that was mounted, else the shareware one the image was built
 * with (scripts/fetch-shareware.sh), so that a container with nothing mounted still plays.
 */
final class Iwad
{
    /** Where the Dockerfile puts the shareware IWAD, from the project's root */
    public const string SHAREWARE = 'shareware/doom1.wad';

    /**
     * @param string $root the project's root
     * @param string|null $named what `WAD=` says, if it does
     * @return array{path: string, name: string} the file; and the name to give the game it as, which is how the game tells which it has
     */
    public static function choose(string $root, ?string $named): array
    {
        if ($named !== null && $named !== '')
        {
            // NB: One that is asked for by name and isn't there is an error, not a reason to play another
            if (!\is_file($named))
                throw new \RuntimeException("No WAD at $named");

            return self::as($named);
        }

        foreach (["$root/DOOM.WAD", "$root/" . self::SHAREWARE] as $path)
        {
            if (\is_file($path))
                return self::as($path);
        }

        throw new \RuntimeException("No WAD: mount your DOOM.WAD at $root/DOOM.WAD, or set WAD=");
    }

    /**
     * doom1.wad is how the game knows it has the shareware episode, doomu.wad that it has the Ultimate Doom's four (it looks for each by
     * its name, in the directory it is run in)
     *
     * @return array{path: string, name: string}
     */
    private static function as(string $path): array
    {
        $shareware = \strtolower(\basename($path)) === 'doom1.wad';

        return ['path' => (string) \realpath($path), 'name' => $shareware ? 'doom1.wad' : 'doomu.wad'];
    }
}
