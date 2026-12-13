<?php

namespace PerryRylance\PhpDoom\Trace;

use PerryRylance\PhpDoom\Exceptions\TransformException;

/**
 * A trace of a run of the game (see reference/README.md), as the reference and the port both write it.
 *
 *   T <tic> <hash>             the state after a tic
 *   F <tic> <hash>             a finished frame
 *   R <tic> <value> <caller>   a call to P_Random, `r` one to M_Random
 *   D <tic> <kind> <i> <name> <value>   one field of the state, at the tic that was asked for
 *   E <tic>                    the end
 *
 * Hashes are 64 bits and are kept as PHP ints, which are signed 64: the bits are the same, and equal means equal.
 */
final class Trace
{
    /**
     * @param array<int, int> $states tic => state hash
     * @param list<array{int, int, string}> $randoms tic, value, caller, in order
     * @param list<array{int, int, string}> $menuRandoms the same for M_Random
     * @param list<array{int, int}> $frames tic, hash, in order
     * @param array<int, array<string, int>> $details tic => "kind index name" => value
     */
    public function __construct(
        public array $states,
        public array $randoms,
        public array $menuRandoms,
        public array $frames,
        public array $details,
        public ?int $end
    ) {}

    public static function load(string $path): self
    {
        $text = is_file($path) ? file_get_contents($path) : false;

        if ($text === false)
            throw new TransformException("Couldn't read the trace $path");

        return self::parse($text);
    }

    public static function parse(string $text): self
    {
        $states = [];
        $randoms = [];
        $menu = [];
        $frames = [];
        $details = [];
        $end = null;

        foreach (explode("\n", $text) as $i => $line)
        {
            if ($line === '')
                continue;

            $number = $i + 1;
            $parts = explode(' ', $line);
            $kind = $parts[0];

            switch ($kind)
            {
                case 'T':
                case 'F':
                    if (count($parts) !== 3)
                        throw new TransformException("line $number: expected '$kind <tic> <hash>', got '$line'");

                    $tic = self::hex($parts[1], $number, $line);
                    $hash = self::hash($parts[2], $number, $line);

                    if ($kind === 'T')
                        $states[$tic] = $hash;
                    else
                        $frames []= [$tic, $hash];

                    break;

                case 'R':
                case 'r':
                    if (count($parts) !== 4)
                        throw new TransformException("line $number: expected '$kind <tic> <value> <caller>', got '$line'");

                    $call = [self::hex($parts[1], $number, $line), self::hex($parts[2], $number, $line), $parts[3]];

                    if ($kind === 'R')
                        $randoms []= $call;
                    else
                        $menu []= $call;

                    break;

                case 'D':
                    if (count($parts) !== 6)
                        throw new TransformException("line $number: expected 'D <tic> <kind> <index> <name> <value>', got '$line'");

                    if (preg_match('/^-?\d+$/', $parts[5]) !== 1)
                        throw new TransformException("line $number: '$parts[5]' is not a number");

                    $details[self::hex($parts[1], $number, $line)]["$parts[2] $parts[3] $parts[4]"] = (int) $parts[5];

                    break;

                case 'E':
                    if (count($parts) !== 2)
                        throw new TransformException("line $number: expected 'E <tic>', got '$line'");

                    $end = self::hex($parts[1], $number, $line);

                    break;

                default:
                    throw new TransformException("line $number: unknown kind '$kind' in '$line'");
            }
        }

        return new self($states, $randoms, $menu, $frames, $details, $end);
    }

    private static function hex(string $text, int $line, string $whole): int
    {
        if (preg_match('/^[0-9a-f]{1,8}$/', $text) !== 1)
            throw new TransformException("line $line: '$text' is not a hex number in '$whole'");

        return (int) hexdec($text);
    }

    private static function hash(string $text, int $line, string $whole): int
    {
        if (preg_match('/^[0-9a-f]{1,16}$/', $text) !== 1)
            throw new TransformException("line $line: '$text' is not a 64-bit hash in '$whole'");

        // NB: hexdec gives a float over PHP_INT_MAX, so it is done in two halves
        $padded = str_pad($text, 16, '0', STR_PAD_LEFT);

        return ((int) hexdec(substr($padded, 0, 8)) << 32) | (int) hexdec(substr($padded, 8, 8));
    }
}
