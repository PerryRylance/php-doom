// The tracing and the clock (see reference/README.md). Linked with --wrap=G_Ticker and --wrap=I_GetTime, so the
// game's own code is not edited.

#include <stdio.h>
#include <stdlib.h>
#include <stdint.h>

#include "doomstat.h"
#include "d_player.h"
#include "p_local.h"
#include "r_state.h"
#include "info.h"

#include "harness.h"

extern int rndindex;
extern int prndindex;

void __real_G_Ticker(void);

static FILE *phpdoom_trace = NULL;
static int opened = 0;

static void close_trace(void)
{
    if (phpdoom_trace != NULL)
    {
        fprintf(phpdoom_trace, "E %x\n", gametic);
        fclose(phpdoom_trace);
        phpdoom_trace = NULL;
    }
}

static void open_trace(void)
{
    const char *path;

    if (opened)
        return;

    opened = 1;
    path = getenv("PHPDOOM_TRACE");

    if (path != NULL && path[0] != '\0')
    {
        phpdoom_trace = fopen(path, "w");

        if (phpdoom_trace == NULL)
        {
            perror(path);
            exit(1);
        }

        atexit(close_trace);
    }
}

// FNV-1a, 64 bit
#define FNV_OFFSET 0xcbf29ce484222325ULL
#define FNV_PRIME 0x100000001b3ULL

static uint64_t hash_byte(uint64_t h, unsigned char b)
{
    return (h ^ b) * FNV_PRIME;
}

// A 32-bit word is four bytes, least significant first, whatever the host
static uint64_t hash_int(uint64_t h, int32_t v)
{
    uint32_t u = (uint32_t) v;

    h = hash_byte(h, u & 0xFF);
    h = hash_byte(h, (u >> 8) & 0xFF);
    h = hash_byte(h, (u >> 16) & 0xFF);

    return hash_byte(h, (u >> 24) & 0xFF);
}

static uint64_t hash_player(uint64_t h, const player_t *p)
{
    int i;

    h = hash_int(h, p->playerstate);
    h = hash_int(h, p->health);
    h = hash_int(h, p->armorpoints);
    h = hash_int(h, p->armortype);
    h = hash_int(h, p->readyweapon);
    h = hash_int(h, p->pendingweapon);
    h = hash_int(h, p->viewz);
    h = hash_int(h, p->viewheight);
    h = hash_int(h, p->deltaviewheight);
    h = hash_int(h, p->bob);
    h = hash_int(h, p->killcount);
    h = hash_int(h, p->itemcount);
    h = hash_int(h, p->secretcount);
    h = hash_int(h, p->damagecount);
    h = hash_int(h, p->bonuscount);
    h = hash_int(h, p->refire);
    h = hash_int(h, p->extralight);
    h = hash_int(h, p->fixedcolormap);

    for (i = 0; i < NUMPOWERS; i++)
        h = hash_int(h, p->powers[i]);

    for (i = 0; i < NUMCARDS; i++)
        h = hash_int(h, p->cards[i]);

    for (i = 0; i < NUMWEAPONS; i++)
        h = hash_int(h, p->weaponowned[i]);

    for (i = 0; i < NUMAMMO; i++)
    {
        h = hash_int(h, p->ammo[i]);
        h = hash_int(h, p->maxammo[i]);
    }

    for (i = 0; i < NUMPSPRITES; i++)
    {
        h = hash_int(h, p->psprites[i].state == NULL ? -1 : (int) (p->psprites[i].state - states));
        h = hash_int(h, p->psprites[i].tics);
        h = hash_int(h, p->psprites[i].sx);
        h = hash_int(h, p->psprites[i].sy);
    }

    return h;
}

static uint64_t state_hash(void)
{
    uint64_t h = FNV_OFFSET;
    thinker_t *th;
    int i;

    h = hash_int(h, prndindex);
    h = hash_int(h, rndindex);

    for (th = thinkercap.next; th != &thinkercap; th = th->next)
    {
        mobj_t *mo;

        if (th->function.acp1 != (actionf_p1) P_MobjThinker)
            continue;

        mo = (mobj_t *) th;

        h = hash_int(h, mo->type);
        h = hash_int(h, mo->x);
        h = hash_int(h, mo->y);
        h = hash_int(h, mo->z);
        h = hash_int(h, (int32_t) mo->angle);
        h = hash_int(h, mo->momx);
        h = hash_int(h, mo->momy);
        h = hash_int(h, mo->momz);
        h = hash_int(h, mo->health);
        h = hash_int(h, mo->flags);
        h = hash_int(h, mo->tics);
        h = hash_int(h, mo->state == NULL ? -1 : (int) (mo->state - states));
    }

    h = hash_player(h, &players[0]);

    for (i = 0; i < numsectors; i++)
    {
        h = hash_int(h, sectors[i].floorheight);
        h = hash_int(h, sectors[i].ceilingheight);
        h = hash_int(h, sectors[i].lightlevel);
    }

    return h;
}

void __wrap_G_Ticker(void)
{
    open_trace();

    __real_G_Ticker();

    if (phpdoom_trace != NULL)
        fprintf(phpdoom_trace, "T %x %016llx\n", gametic, (unsigned long long) state_hash());
}

void harness_frame(const unsigned char *pixels, int count, const unsigned char *palette, int palette_count)
{
    uint64_t h = FNV_OFFSET;
    int i;

    open_trace();

    if (phpdoom_trace == NULL)
        return;

    for (i = 0; i < count; i++)
        h = hash_byte(h, pixels[i]);

    for (i = 0; i < palette_count; i++)
        h = hash_byte(h, palette[i]);

    fprintf(phpdoom_trace, "F %x %016llx\n", gametic, (unsigned long long) h);
}

// One more every time it is asked, so the same game plays out the same way every run
int __wrap_I_GetTime(void)
{
    static int now = 0;

    return ++now;
}
