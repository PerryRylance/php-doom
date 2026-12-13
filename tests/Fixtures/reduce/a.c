#include "shared.h"
#include "second.h"

int counter = 5;
const int table[3] = { 1, 2, 3 };
int partial[5] = { 1, 2 };
MAKE_VAR(one) = 3;

int add(int a, int b)
{
    int local = a + b;
    point_t p = { local, 2 };

    counter += p.x;

    return local;
}
