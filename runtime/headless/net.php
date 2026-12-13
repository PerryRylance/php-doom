<?php

// Replacement for i_net.c, of which only the single-player path is used (the reference never gives -net): the rest is UDP sockets.
// Hand-written. Analysed against the generated code (phpstan.built.neon).

namespace Doom;

const DOOMCOM_ID = 0x12345678;

function I_InitNetwork(): void
{
    $memory = Machine::$memory;
    $doomcom = malloc(doomcom_t::SIZEOF);

    $memory->memset($doomcom, 0, doomcom_t::SIZEOF);
    $GLOBALS[G::DOOMCOM] = $doomcom;

    $argc = $GLOBALS[G::MYARGC];
    $argv = $GLOBALS[G::MYARGV];

    // NB: myargv[i + 1][0] - '0'
    $first = static fn(int $i): int => $memory->read8s($memory->read32u($argv + ($i + 1) * 4));

    $i = M_CheckParm(Machine::cstring('-dup'));

    if ($i !== 0 && $i < $argc - 1)
        $memory->write16($doomcom + doomcom_t::TICDUP, \max(1, \min(9, $first($i) - 48)));
    else
        $memory->write16($doomcom + doomcom_t::TICDUP, 1);

    $memory->write16($doomcom + doomcom_t::EXTRATICS, M_CheckParm(Machine::cstring('-extratic')) !== 0 ? 1 : 0);

    // NB: -port only changes the port of a network game
    if (M_CheckParm(Machine::cstring('-net')) !== 0)
        I_Error(Machine::cstring('Network games are not supported: no sockets'));

    // single player game
    $GLOBALS[G::NETGAME] = 0;
    $memory->write32($doomcom + doomcom_t::ID, DOOMCOM_ID);
    $memory->write16($doomcom + doomcom_t::NUMPLAYERS, 1);
    $memory->write16($doomcom + doomcom_t::NUMNODES, 1);
    $memory->write16($doomcom + doomcom_t::DEATHMATCH, 0);
    $memory->write16($doomcom + doomcom_t::CONSOLEPLAYER, 0);
}

function I_NetCmd(): void
{
    throw new \RuntimeException('I_NetCmd: there is no network');
}
