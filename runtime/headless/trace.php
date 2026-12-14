<?php

// The tracing of the reference (reference/harness.c), for the port: the same lines in the same format, so that
// compare-traces.php can read both. Where the reference wraps a function with the linker's --wrap, translate.php names the
// translated function `__real_<name>` and the wrapper here is `<name>`.
//
//     T <gametic> <state hash>     after every G_Ticker
//     F <gametic> <frame hash>     every I_FinishUpdate
//     R/r <gametic> <value> <caller>  every P_Random / M_Random
//     D <gametic> <kind> <i> <name> <value>  the whole state, for the tic in PHPDOOM_DETAIL_TIC (hex)
//     E <gametic>                  at exit
//
// Hand-written. Analysed against the generated code (phpstan.built.neon).

namespace Doom;

/**
 * FNV-1a, 64 bit, in two 32-bit halves because PHP turns a product that overflows its 64-bit int into a float. The prime is
 * 2^40 + 435, so a step is `h * 435 + (h << 40)`, each of which stays inside an int when the halves are worked on apart.
 */
final class Fnv64
{
    private int $hi = 0xcbf29ce4;
    private int $lo = 0x84222325;

    public function byte(int $byte): void
    {
        $lo = $this->lo ^ $byte;
        $low = $lo * 435;
        $high = $this->hi * 435 + ($low >> 32);

        $this->lo = $low & 0xFFFFFFFF;
        $this->hi = ($high + (($lo & 0xFFFFFF) << 8)) & 0xFFFFFFFF;
    }

    /**
     * A 32-bit word is four bytes, least significant first.
     */
    public function word(int $value): void
    {
        $this->byte($value & 0xFF);
        $this->byte(($value >> 8) & 0xFF);
        $this->byte(($value >> 16) & 0xFF);
        $this->byte(($value >> 24) & 0xFF);
    }

    public function bytes(string $bytes): void
    {
        $hi = $this->hi;
        $lo = $this->lo;

        for ($i = 0, $n = \strlen($bytes); $i < $n; $i++)
        {
            $lo ^= \ord($bytes[$i]);
            $low = $lo * 435;
            $high = $hi * 435 + ($low >> 32);
            $hi = ($high + (($lo & 0xFFFFFF) << 8)) & 0xFFFFFFFF;
            $lo = $low & 0xFFFFFFFF;
        }

        $this->hi = $hi;
        $this->lo = $lo;
    }

    public function hex(): string
    {
        return \sprintf('%08x%08x', $this->hi, $this->lo);
    }
}

final class Trace
{
    private static bool $opened = false;

    /** @var resource|null */
    private static $file = null;

    private static ?int $detail = null;

    /**
     * Whether a trace is being written, opening it the first time that is asked (PHPDOOM_TRACE is its path).
     */
    public static function active(): bool
    {
        if (!self::$opened)
        {
            self::$opened = true;

            $path = \getenv('PHPDOOM_TRACE');

            if (\is_string($path) && $path !== '')
            {
                $file = \fopen($path, 'w');

                if ($file === false)
                    throw new \RuntimeException("Couldn't open the trace $path");

                self::$file = $file;

                // NB: The reference's atexit
                \register_shutdown_function(static function (): void
                {
                    if (self::$file !== null)
                    {
                        \fwrite(self::$file, \sprintf("E %x\n", self::tic()));
                        \fclose(self::$file);
                        self::$file = null;
                    }
                });
            }
        }

        return self::$file !== null;
    }

    public static function tic(): int
    {
        return $GLOBALS[G::GAMETIC];
    }

    public static function line(string $line): void
    {
        if (self::$file !== null)
            \fwrite(self::$file, $line . "\n");
    }

    private static function detailTic(): int
    {
        if (self::$detail === null)
        {
            $text = \getenv('PHPDOOM_DETAIL_TIC');

            self::$detail = \is_string($text) && $text !== '' ? (int) \hexdec($text) : -1;
        }

        return self::$detail;
    }

    public static function afterTic(): void
    {
        self::line(\sprintf('T %x %s', self::tic(), self::stateHash()));

        if (self::tic() === self::detailTic())
        {
            $tic = self::tic();

            self::walk(static function (string $kind, int $index, string $name, int $value) use ($tic): void
            {
                self::line(\sprintf('D %x %s %d %s %d', $tic, $kind, $index, $name, $value));
            });
        }
    }

    public static function random(string $kind, int $value, string $caller): void
    {
        self::line(\sprintf('%s %x %x %s', $kind, self::tic(), $value, $caller));
    }

    /**
     * The function that called the one that called this, as the reference's dladdr gives it: its name, or `?` for one that
     * is private to its file (which has no entry in the dynamic symbol table).
     */
    public static function caller(): string
    {
        $frames = \debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 3);
        $name = $frames[2]['function'] ?? '?';
        $name = \str_starts_with($name, 'Doom\\') ? \substr($name, 5) : $name;

        return isset(Funcs::$static[$name]) ? '?' : $name;
    }

    /**
     * The frame: the 320x200 indexed pixels, then the palette that would be shown.
     */
    public static function frame(string $pixels, string $palette): void
    {
        $hash = new Fnv64();

        $hash->bytes($pixels);
        $hash->bytes($palette);

        self::line(\sprintf('F %x %s', self::tic(), $hash->hex()));
    }

    public static function stateHash(): string
    {
        $hash = new Fnv64();

        self::walk(static function (string $kind, int $index, string $name, int $value) use ($hash): void
        {
            $hash->word($value);
        });

        return $hash->hex();
    }

    /**
     * The state is walked once, by name, and both the hash and the detail dump are made from that walk.
     *
     * @param callable(string, int, string, int): void $visit
     */
    public static function walk(callable $visit): void
    {
        $memory = Machine::$memory;

        $visit('random', 0, 'prndindex', $GLOBALS[G::PRNDINDEX]);
        $visit('random', 0, 'rndindex', $GLOBALS[G::RNDINDEX]);

        // NB: The thinkers and the sectors are of a level, and outside one (the title, the demo screens, the intermission) there are none,
        // or what is left of the last one: the list isn't set up, or its memory has been freed
        $inLevel = $GLOBALS[G::GAMESTATE] === GS_LEVEL;

        if ($inLevel)
        {
            // NB: Mobjs are numbered by their place in the thinker list, which is the order they act in
            $cap = A::THINKERCAP;
            $thinker = Funcs::$index['P_MobjThinker'];
            $n = 0;

            for ($th = $memory->read32u($cap + thinker_s::NEXT); $th !== $cap; $th = $memory->read32u($th + thinker_s::NEXT))
            {
                if ($memory->read32u($th + thinker_s::FUNCTION) !== $thinker)
                    continue;

                foreach (['type' => mobj_s::TYPE, 'x' => mobj_s::X, 'y' => mobj_s::Y, 'z' => mobj_s::Z, 'angle' => mobj_s::ANGLE, 'momx' => mobj_s::MOMX, 'momy' => mobj_s::MOMY, 'momz' => mobj_s::MOMZ, 'health' => mobj_s::HEALTH, 'flags' => mobj_s::FLAGS, 'tics' => mobj_s::TICS] as $name => $offset)
                    $visit('mobj', $n, $name, $memory->read32s($th + $offset));

                $visit('mobj', $n, 'state', self::stateIndex($memory->read32u($th + mobj_s::STATE)));

                $n++;
            }
        }

        self::player($visit, A::PLAYERS);

        if ($inLevel)
        {
            $sectors = $GLOBALS[G::SECTORS];

            for ($i = 0, $count = $GLOBALS[G::NUMSECTORS]; $i < $count; $i++)
            {
                $sector = $sectors + $i * sector_t::SIZEOF;

                $visit('sector', $i, 'floorheight', $memory->read32s($sector + sector_t::FLOORHEIGHT));
                $visit('sector', $i, 'ceilingheight', $memory->read32s($sector + sector_t::CEILINGHEIGHT));
                $visit('sector', $i, 'lightlevel', $memory->read16s($sector + sector_t::LIGHTLEVEL));
            }
        }
    }

    private static function stateIndex(int $state): int
    {
        return $state === 0 ? -1 : \intdiv($state - A::STATES, state_t::SIZEOF);
    }

    /**
     * @param callable(string, int, string, int): void $visit
     */
    private static function player(callable $visit, int $p): void
    {
        $memory = Machine::$memory;

        foreach (['playerstate' => player_s::PLAYERSTATE, 'health' => player_s::HEALTH, 'armorpoints' => player_s::ARMORPOINTS, 'armortype' => player_s::ARMORTYPE, 'readyweapon' => player_s::READYWEAPON, 'pendingweapon' => player_s::PENDINGWEAPON, 'viewz' => player_s::VIEWZ, 'viewheight' => player_s::VIEWHEIGHT, 'deltaviewheight' => player_s::DELTAVIEWHEIGHT, 'bob' => player_s::BOB, 'killcount' => player_s::KILLCOUNT, 'itemcount' => player_s::ITEMCOUNT, 'secretcount' => player_s::SECRETCOUNT, 'damagecount' => player_s::DAMAGECOUNT, 'bonuscount' => player_s::BONUSCOUNT, 'refire' => player_s::REFIRE, 'extralight' => player_s::EXTRALIGHT, 'fixedcolormap' => player_s::FIXEDCOLORMAP] as $name => $offset)
            $visit('player', 0, $name, $memory->read32s($p + $offset));

        for ($i = 0; $i < NUMPOWERS; $i++)
            $visit('player', 0, "powers[$i]", $memory->read32s($p + player_s::POWERS + $i * 4));

        for ($i = 0; $i < NUMCARDS; $i++)
            $visit('player', 0, "cards[$i]", $memory->read32s($p + player_s::CARDS + $i * 4));

        for ($i = 0; $i < NUMWEAPONS; $i++)
            $visit('player', 0, "weaponowned[$i]", $memory->read32s($p + player_s::WEAPONOWNED + $i * 4));

        for ($i = 0; $i < NUMAMMO; $i++)
        {
            $visit('player', 0, "ammo[$i]", $memory->read32s($p + player_s::AMMO + $i * 4));
            $visit('player', 0, "maxammo[$i]", $memory->read32s($p + player_s::MAXAMMO + $i * 4));
        }

        for ($i = 0; $i < NUMPSPRITES; $i++)
        {
            $sprite = $p + player_s::PSPRITES + $i * pspdef_t::SIZEOF;

            $visit('player', 0, "psprite[$i].state", self::stateIndex($memory->read32u($sprite + pspdef_t::STATE)));
            $visit('player', 0, "psprite[$i].tics", $memory->read32s($sprite + pspdef_t::TICS));
            $visit('player', 0, "psprite[$i].sx", $memory->read32s($sprite + pspdef_t::SX));
            $visit('player', 0, "psprite[$i].sy", $memory->read32s($sprite + pspdef_t::SY));
        }
    }
}

// ---------------------------------------------------------------- the wrappers: the reference's --wrap

function G_Ticker(): void
{
    Trace::active();

    __real_G_Ticker();

    if (Trace::active())
        Trace::afterTic();

    // NB: A run that isn't a demo has no end of its own: PHPDOOM_STOP_TIC=<decimal> ends it after that tic
    static $stop = null;

    $stop ??= (int) (\getenv('PHPDOOM_STOP_TIC') ?: 0);

    if ($stop > 0 && Trace::tic() >= $stop)
        exit(0);
}

function P_Random(): int
{
    $value = __real_P_Random();

    if (Trace::active())
        Trace::random('R', $value, Trace::caller());

    return $value;
}

function M_Random(): int
{
    $value = __real_M_Random();

    if (Trace::active())
        Trace::random('r', $value, Trace::caller());

    return $value;
}
