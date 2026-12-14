// The tracing and the clock (see reference/README.md). Linked with --wrap=G_Ticker and --wrap=I_GetTime, so the
// game's own code is not edited.

#define _GNU_SOURCE

#include <stdio.h>
#include <stdlib.h>
#include <stdint.h>
#include <string.h>
#include <dlfcn.h>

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

// The state is walked once, by name, and both the hash and the detail dump are made from that walk, so what is hashed and
// what can be inspected can't drift apart
typedef void (*visit_fn)(void *ctx, const char *kind, int index, const char *name, int32_t value);

static void walk_player(visit_fn v, void *ctx, const player_t *p)
{
    int i;
    char name[24];

#define PF(field) v(ctx, "player", 0, #field, (int32_t) p->field)
    PF(playerstate); PF(health); PF(armorpoints); PF(armortype); PF(readyweapon); PF(pendingweapon);
    PF(viewz); PF(viewheight); PF(deltaviewheight); PF(bob);
    PF(killcount); PF(itemcount); PF(secretcount); PF(damagecount); PF(bonuscount);
    PF(refire); PF(extralight); PF(fixedcolormap);
#undef PF

    for (i = 0; i < NUMPOWERS; i++)
    {
        sprintf(name, "powers[%d]", i);
        v(ctx, "player", 0, name, p->powers[i]);
    }

    for (i = 0; i < NUMCARDS; i++)
    {
        sprintf(name, "cards[%d]", i);
        v(ctx, "player", 0, name, p->cards[i]);
    }

    for (i = 0; i < NUMWEAPONS; i++)
    {
        sprintf(name, "weaponowned[%d]", i);
        v(ctx, "player", 0, name, p->weaponowned[i]);
    }

    for (i = 0; i < NUMAMMO; i++)
    {
        sprintf(name, "ammo[%d]", i);
        v(ctx, "player", 0, name, p->ammo[i]);
        sprintf(name, "maxammo[%d]", i);
        v(ctx, "player", 0, name, p->maxammo[i]);
    }

    for (i = 0; i < NUMPSPRITES; i++)
    {
        sprintf(name, "psprite[%d].state", i);
        v(ctx, "player", 0, name, p->psprites[i].state == NULL ? -1 : (int32_t) (p->psprites[i].state - states));
        sprintf(name, "psprite[%d].tics", i);
        v(ctx, "player", 0, name, p->psprites[i].tics);
        sprintf(name, "psprite[%d].sx", i);
        v(ctx, "player", 0, name, p->psprites[i].sx);
        sprintf(name, "psprite[%d].sy", i);
        v(ctx, "player", 0, name, p->psprites[i].sy);
    }
}

static void walk_state(visit_fn v, void *ctx)
{
    thinker_t *th;
    int i, n = 0;

    v(ctx, "random", 0, "prndindex", prndindex);
    v(ctx, "random", 0, "rndindex", rndindex);

    // NB: The thinkers and the sectors are of a level, and outside one (the title, the demo screens, the intermission) there are none,
    // or what is left of the last one: the list isn't set up, or its memory has been freed
    if (gamestate == GS_LEVEL)
    {
        // NB: Mobjs are numbered by their place in the thinker list, which is the order they act in
        for (th = thinkercap.next; th != &thinkercap; th = th->next)
        {
            mobj_t *mo;

            if (th->function.acp1 != (actionf_p1) P_MobjThinker)
                continue;

            mo = (mobj_t *) th;

            v(ctx, "mobj", n, "type", mo->type);
            v(ctx, "mobj", n, "x", mo->x);
            v(ctx, "mobj", n, "y", mo->y);
            v(ctx, "mobj", n, "z", mo->z);
            v(ctx, "mobj", n, "angle", (int32_t) mo->angle);
            v(ctx, "mobj", n, "momx", mo->momx);
            v(ctx, "mobj", n, "momy", mo->momy);
            v(ctx, "mobj", n, "momz", mo->momz);
            v(ctx, "mobj", n, "health", mo->health);
            v(ctx, "mobj", n, "flags", mo->flags);
            v(ctx, "mobj", n, "tics", mo->tics);
            v(ctx, "mobj", n, "state", mo->state == NULL ? -1 : (int32_t) (mo->state - states));

            n++;
        }
    }

    walk_player(v, ctx, &players[0]);

    if (gamestate == GS_LEVEL)
    {
        for (i = 0; i < numsectors; i++)
        {
            v(ctx, "sector", i, "floorheight", sectors[i].floorheight);
            v(ctx, "sector", i, "ceilingheight", sectors[i].ceilingheight);
            v(ctx, "sector", i, "lightlevel", sectors[i].lightlevel);
        }
    }
}

static void hash_visit(void *ctx, const char *kind, int index, const char *name, int32_t value)
{
    (void) kind; (void) index; (void) name;

    *(uint64_t *) ctx = hash_int(*(uint64_t *) ctx, value);
}

static void print_visit(void *ctx, const char *kind, int index, const char *name, int32_t value)
{
    fprintf((FILE *) ctx, "D %x %s %d %s %d\n", gametic, kind, index, name, value);
}

static uint64_t state_hash(void)
{
    uint64_t h = FNV_OFFSET;

    walk_state(hash_visit, &h);

    return h;
}

static int detail_tic(void)
{
    static int tic = -2;

    if (tic == -2)
    {
        const char *text = getenv("PHPDOOM_DETAIL_TIC");

        tic = (text != NULL && text[0] != '\0') ? (int) strtol(text, NULL, 16) : -1;
    }

    return tic;
}

// Where a call came from, by name, for the random log. A static function has no entry in the dynamic symbol table
static const char *caller_name(void *address)
{
    Dl_info info;

    if (dladdr(address, &info) && info.dli_sname != NULL)
        return info.dli_sname;

    return "?";
}

// A run that isn't a demo has no end of its own: PHPDOOM_STOP_TIC=<decimal> ends it after that tic
static int stop_tic(void)
{
    static int stop = -1;

    if (stop < 0)
    {
        const char *text = getenv("PHPDOOM_STOP_TIC");

        stop = text != NULL && text[0] != '\0' ? atoi(text) : 0;
    }

    return stop;
}

void __wrap_G_Ticker(void)
{
    open_trace();

    __real_G_Ticker();

    if (phpdoom_trace != NULL)
    {
        fprintf(phpdoom_trace, "T %x %016llx\n", gametic, (unsigned long long) state_hash());

        if (gametic == detail_tic())
            walk_state(print_visit, phpdoom_trace);
    }

    if (stop_tic() > 0 && gametic >= stop_tic())
        exit(0);
}

int __real_P_Random(void);
int __real_M_Random(void);

// Every call to the game's random number generators is logged with the function that made it. The sequence of calls is
// what drives the game, so the first one that differs usually names the function that went wrong
int __wrap_P_Random(void)
{
    int value = __real_P_Random();

    open_trace();

    if (phpdoom_trace != NULL)
        fprintf(phpdoom_trace, "R %x %x %s\n", gametic, value, caller_name(__builtin_return_address(0)));

    return value;
}

int __wrap_M_Random(void)
{
    int value = __real_M_Random();

    open_trace();

    if (phpdoom_trace != NULL)
        fprintf(phpdoom_trace, "r %x %x %s\n", gametic, value, caller_name(__builtin_return_address(0)));

    return value;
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
