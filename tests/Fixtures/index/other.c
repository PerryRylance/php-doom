#include "escape.h"

static int hidden[2];

static void take(int *p) { *p = 1; }

void other(void)
{
    take(shared_arr);
    take(hidden);
    hidden[1] = shared_scalar;
}
