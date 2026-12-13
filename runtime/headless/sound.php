<?php

// Headless replacement for i_sound.c: the same as reference/i_sound.c. Nothing is played. What the game can observe is kept:
// lump numbers are looked up as the original does, so the zone is used the same way, and a started sound has a handle.
//
// Hand-written. Analysed against the generated code (phpstan.built.neon).

namespace Doom;

final class Sound
{
    public static int $nextHandle = 1;

    public static int $nameBuffer = 0;
}

function I_InitSound(): void
{
}

function I_UpdateSound(): void
{
}

function I_SubmitSound(): void
{
}

function I_ShutdownSound(): void
{
}

function I_SetChannels(): void
{
}

function I_GetSfxLumpNum(int $sfx): int
{
    // NB: sprintf (namebuf, "ds%s", sfx->name)
    if (Sound::$nameBuffer === 0)
        Sound::$nameBuffer = malloc(9);

    Machine::$memory->writeBytes(Sound::$nameBuffer, 'ds' . Machine::$memory->readCString(Machine::$memory->read32u($sfx + sfxinfo_struct::NAME)) . "\0");

    return W_GetNumForName(Sound::$nameBuffer);
}

function I_StartSound(int $id, int $vol, int $sep, int $pitch, int $priority): int
{
    return Sound::$nextHandle++;
}

function I_StopSound(int $handle): void
{
}

function I_SoundIsPlaying(int $handle): int
{
    return 0;
}

function I_UpdateSoundParams(int $handle, int $vol, int $sep, int $pitch): void
{
}

function I_InitMusic(): void
{
}

function I_ShutdownMusic(): void
{
}

function I_SetMusicVolume(int $volume): void
{
}

function I_PauseSong(int $handle): void
{
}

function I_ResumeSong(int $handle): void
{
}

function I_RegisterSong(int $data): int
{
    return 1;
}

function I_PlaySong(int $handle, int $looping): void
{
}

function I_StopSong(int $handle): void
{
}

function I_UnRegisterSong(int $handle): void
{
}
