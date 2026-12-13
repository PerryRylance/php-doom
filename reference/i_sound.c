// Headless replacement for linuxdoom-1.10/i_sound.c (see reference/README.md).
//
// Nothing is played. What the game can observe is kept: lump numbers are looked up as the original does, so the
// zone is used the same way, and a started sound has a handle that stays playing until stopped.

#include <stdio.h>
#include <string.h>

#include "i_sound.h"
#include "w_wad.h"

// NB: SNDSERV is defined (as 0), so the declarations in i_sound.h are for these, and m_misc.c's defaults point at them
FILE *sndserver = NULL;
char *sndserver_filename = "";

void I_InitSound() {}
void I_UpdateSound(void) {}
void I_SubmitSound(void) {}
void I_ShutdownSound(void) {}
void I_SetChannels() {}

int I_GetSfxLumpNum(sfxinfo_t *sfx)
{
    char namebuf[9];

    sprintf(namebuf, "ds%s", sfx->name);

    return W_GetNumForName(namebuf);
}

static int next_handle = 1;

int I_StartSound(int id, int vol, int sep, int pitch, int priority)
{
    (void) id; (void) vol; (void) sep; (void) pitch; (void) priority;

    return next_handle++;
}

void I_StopSound(int handle) { (void) handle; }

int I_SoundIsPlaying(int handle)
{
    (void) handle;

    return 0;
}

void I_UpdateSoundParams(int handle, int vol, int sep, int pitch)
{
    (void) handle; (void) vol; (void) sep; (void) pitch;
}

void I_InitMusic(void) {}
void I_ShutdownMusic(void) {}
void I_SetMusicVolume(int volume) { (void) volume; }
void I_PauseSong(int handle) { (void) handle; }
void I_ResumeSong(int handle) { (void) handle; }

int I_RegisterSong(void *data)
{
    (void) data;

    return 1;
}

void I_PlaySong(int handle, int looping) { (void) handle; (void) looping; }
void I_StopSong(int handle) { (void) handle; }
void I_UnRegisterSong(int handle) { (void) handle; }
