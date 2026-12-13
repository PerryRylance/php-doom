// Loads a WAD through Doom's own w_wad.c and z_zone.c, natively (i386), and reports what came out: the lump directory, a hash of
// every lump's bytes read through the zone, and how much of the zone is free as it fills and purges. wadreport.php does the same
// through the translated functions, and tests/Unit/Translate/WadTest.php compares the two.
//
// Only I_Error and I_ZoneBase are replaced; everything else is the original.

#include <stdio.h>
#include <stdlib.h>
#include <stdarg.h>
#include <string.h>

#include "doomtype.h"
#include "w_wad.h"
#include "z_zone.h"

void I_Error(char *error, ...)
{
    va_list arguments;

    va_start(arguments, error);
    printf("I_Error: ");
    vprintf(error, arguments);
    printf("\n");
    va_end(arguments);
    exit(1);
}

byte *I_ZoneBase(int *size)
{
    *size = 6 * 1024 * 1024;

    return (byte *) malloc(*size);
}

static unsigned fnv(const unsigned char *bytes, int length)
{
    unsigned hash = 2166136261u;

    for (int i = 0; i < length; i++)
        hash = (hash ^ bytes[i]) * 16777619u;

    return hash;
}

int main(int argc, char **argv)
{
    char *files[2] = {argv[1], 0};
    static char *names[] = {"PLAYPAL", "COLORMAP", "E1M1", "E1M9", "DEMO1", "TITLEPIC", "playpal", "Playpal", "NOSUCHLUMP", "S_END", "F_START", "THINGS", 0};

    Z_Init();
    printf("free %d\n", Z_FreeMemory());

    W_InitMultipleFiles(files);

    printf("lumps %d\n", numlumps);
    printf("free %d\n", Z_FreeMemory());

    for (char **name = names; *name; name++)
        printf("N %s %d\n", *name, W_CheckNumForName(*name));

    printf("G %d %d\n", W_GetNumForName("PLAYPAL"), W_LumpLength(W_GetNumForName("PLAYPAL")));

    for (int i = 0; i < numlumps; i++)
    {
        // NB: A few are kept for good, so the zone fragments as the cache fills and is purged around them
        int tag = i % 97 == 0 && lumpinfo[i].size < 20000 ? PU_STATIC : PU_CACHE;
        unsigned char *data = W_CacheLumpNum(i, tag);

        printf("L %d %.8s %d %d %08x\n", i, lumpinfo[i].name, lumpinfo[i].position, lumpinfo[i].size, fnv(data, W_LumpLength(i)));

        if (i % 100 == 0)
            printf("free %d\n", Z_FreeMemory());
    }

    Z_CheckHeap();
    printf("free %d\n", Z_FreeMemory());

    // NB: Again, so that what was purged is read back in
    for (int i = 0; i < numlumps; i += 7)
        printf("R %d %08x\n", i, fnv(W_CacheLumpNum(i, PU_CACHE), W_LumpLength(i)));

    Z_FreeTags(PU_CACHE, PU_CACHE);
    printf("free %d\n", Z_FreeMemory());

    return 0;
}
