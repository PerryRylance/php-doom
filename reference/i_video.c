// Headless replacement for linuxdoom-1.10/i_video.c (see reference/README.md).
//
// There is no window. screens[0] is an ordinary buffer, and each finished frame is hashed
// (indexed pixels, then the gamma-corrected palette that would be shown) and written to the trace.

#include <stdlib.h>
#include <string.h>

#include "doomdef.h"
#include "i_video.h"
#include "v_video.h"

#include "harness.h"

static byte shown[768];

void I_InitGraphics(void)
{
    screens[0] = (byte *) malloc(SCREENWIDTH * SCREENHEIGHT);
}

void I_ShutdownGraphics(void)
{
}

void I_SetPalette(byte *palette)
{
    int i;

    // NB: As UploadNewPalette does: through the gamma table, which is what X would be given
    for (i = 0; i < 768; i++)
        shown[i] = gammatable[usegamma][palette[i]];
}

void I_UpdateNoBlit(void)
{
}

void I_FinishUpdate(void)
{
    harness_frame(screens[0], SCREENWIDTH * SCREENHEIGHT, shown, sizeof shown);
}

void I_ReadScreen(byte *scr)
{
    memcpy(scr, screens[0], SCREENWIDTH * SCREENHEIGHT);
}

// NB: I_WaitVBL, I_BeginRead and I_EndRead are in i_system.c, and unchanged

void I_StartFrame(void)
{
}

void I_StartTic(void)
{
}
