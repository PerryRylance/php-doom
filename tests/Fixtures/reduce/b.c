#include "second.h"
#include "shared.h"

static int helper(point_t *p)
{
    return p->x + (int) K_TWO;
}

int use(void)
{
    point_t q = { 1, 2 };

    return TWICE(helper(&q)) + add(1, 2) + (int) size_of_point();
}
