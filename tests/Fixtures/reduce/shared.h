#include <stddef.h>

#define TWICE(x) ((x) * 2)

typedef int fixed_t;

typedef struct
{
    fixed_t x;
    fixed_t y;
} point_t;

typedef enum
{
    K_ONE = 1,
    K_TWO
} kind_e;

extern int counter;
extern const int table[3];

int add(int a, int b);
size_t size_of_point(void);

#define MAKE_VAR(suffix) int var_##suffix
