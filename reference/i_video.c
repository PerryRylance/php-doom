// Headless replacement for linuxdoom-1.10/i_video.c (see reference/README.md).
//
// There is no window. screens[0] is an ordinary buffer, and each finished frame is hashed
// (indexed pixels, then the gamma-corrected palette that would be shown) and written to the trace.

#include <ctype.h>
#include <stdio.h>
#include <stdlib.h>
#include <string.h>

#include "doomdef.h"
#include "d_event.h"
#include "d_main.h"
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

// Keys, as if typed, for tests: PHPDOOM_INPUT names a file of lines `call down|up key`, where `call` is the number of the call
// to I_StartTic (the first is 1) that posts the event, and `key` is a Doom key code (decimal or 0x..) or a single character.
// The port does the same with the same file (runtime/headless/video.php), and the traces are compared.
typedef struct
{
    int call;
    int type;
    int key;
} scripted_t;

static scripted_t *script = NULL;
static int script_count = 0;
static int script_loaded = 0;
static int tic_calls = 0;

static void load_script(void)
{
    const char *path = getenv("PHPDOOM_INPUT");
    char line[256];
    FILE *file;

    script_loaded = 1;

    if (path == NULL || path[0] == '\0')
        return;

    file = fopen(path, "r");

    if (file == NULL)
    {
        perror(path);
        exit(1);
    }

    while (fgets(line, sizeof line, file) != NULL)
    {
        int call;
        char direction[16], key[32];

        if (line[0] == '#' || sscanf(line, "%d %15s %31s", &call, direction, key) != 3)
            continue;

        script = (scripted_t *) realloc(script, (script_count + 1) * sizeof *script);
        script[script_count].call = call;
        script[script_count].type = strcmp(direction, "up") == 0 ? ev_keyup : ev_keydown;
        script[script_count].key = (strlen(key) == 1 && !isdigit((unsigned char) key[0])) ? (unsigned char) key[0] : (int) strtol(key, NULL, 0);
        script_count++;
    }

    fclose(file);
}

void I_StartTic(void)
{
    int i;

    if (!script_loaded)
        load_script();

    tic_calls++;

    for (i = 0; i < script_count; i++)
    {
        if (script[i].call == tic_calls)
        {
            event_t event;

            event.type = script[i].type;
            event.data1 = script[i].key;
            event.data2 = event.data3 = 0;

            D_PostEvent(&event);
        }
    }
}
