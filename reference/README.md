# The reference build

Doom's original source, compiled natively for i386 with the same compiler and ABI as the translation, made **headless
and deterministic**. It is the ground truth that the PHP port is checked against (`docs/WORKING-PLAN.md`, steps 19 and 20).

Nothing in `external/doom` is changed beyond `patches/prep-doom.patch`. The platform layer is replaced, and the
tracing is added by the linker (`--wrap`), not by editing game code:

| file | what |
|---|---|
| `i_video.c` | no window. `screens[0]` is a buffer, and every `I_FinishUpdate` hashes the frame and palette |
| `i_sound.c` | no sound. Lump lookups and handles behave as the original so that the zone (and so memory) is used the same way |
| `harness.c` | `--wrap`s `G_Ticker` and `I_GetTime`: a deterministic clock, and a state hash after every tic |

## The clock

`I_GetTime` returns a counter that goes up by one **every time it is asked**. Game state depends only on the tic number
(demo input is read by tic), so the clock decides only how tics fall between frames, and a counter that is a function of
the call sequence makes that deterministic too. Anything that has to match this (the PHP platform layer) uses the same rule.

## The trace

Set `PHPDOOM_TRACE=<file>`. One line per event, values in hex, FNV-1a 64 over 32-bit little-endian words (bytes for the
frame):

    T <gametic> <state hash>      after every G_Ticker
    F <gametic> <frame hash>      every I_FinishUpdate: the 320x200 indexed frame, then the gamma-corrected palette
    R <gametic> <value> <caller>  every P_Random call, and the function that made it (r: M_Random)
    D <gametic> <kind> <i> <name> <value>   the whole state, field by field, for the tic in PHPDOOM_DETAIL_TIC (hex)
    E <gametic>                   at exit

The state hash covers, in order: `prndindex` and `rndindex`; every mobj on the thinker list in list order (type, x, y, z,
angle, momx, momy, momz, health, flags, tics, state index); player 0 (state, health, armor, weapons, ammo, powers, keys,
viewz, viewheight, bob, counters); and every sector's floor, ceiling and light. The mobjs and the sectors are only of a level, so they
are left out when `gamestate` isn't `GS_LEVEL` (the title, the demo screens, the intermission: there is no thinker list then, or it is
what is left of a level that has been freed). A demo is always in a level, so this changes nothing for demos.

## Keys and runs that aren't demos

`attract` as the demo (`scripts/run-reference.sh attract`) is no demo: the game as it starts, with its title, demos and credits. It has no
end of its own, so `PHPDOOM_STOP_TIC=<n>` (decimal) ends any run after that tic. `PHPDOOM_INPUT=<file>` types keys into it: lines of
`call down|up key`, `call` being the number of the call of `I_StartTic` that posts the event (the first is 1) and `key` a Doom key code
(`doomdef.h`; decimal or `0x`) or a single character; lines starting `#` are comments. The port reads the same file the same way, so a
scenario is compared like a demo is: `tests/Fixtures/input/` and `composer verify:port`.

## Running

    docker run --rm -v "$PWD/DOOM.WAD:/app/DOOM.WAD:ro" php-doom bash scripts/run-reference.sh demo1

`scripts/run-reference.sh` builds the reference if it isn't, links the WAD as `doomu.wad` (so the game takes it as the
Ultimate Doom it is), and plays the demo.

## Comparing

    php compare-traces.php <expected> <actual>      (composer compare -- ...)

Reports the first difference of each kind, earliest tic first. The `R` sequence is the most telling: the first wrong random
call names the function that went wrong. For *which field*, run both with `PHPDOOM_DETAIL_TIC=<tic>` and compare again.
