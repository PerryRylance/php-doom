/* Compiled by the tests with the same flags as the real objects, and read back by the ELF reader. */

int initialised = 0x12345678;
int zeroed;
short shorts[3] = { 1, -2, 3 };
const char name[] = "doom";
static int hidden = 7;
static char *hidden_text = "hello";

extern int function(int);
int other(int x) { return x; }

int table[4] = { 10, 20, 30, 40 };
int *pointer_into_table = &table[2];
char *greeting = "hello";

typedef struct { char *label; int (*action)(int); int *where; short id; } entry_t;

entry_t entries[2] = {
    { "first", other, &table[1], 5 },
    { "second", function, 0, -6 }
};

int uses_static(void)
{
    static int counter = 9;
    static char buffer[16];

    return counter + buffer[0] + hidden + (hidden_text != 0);
}

int uses_two(int x)
{
    if (x)
    {
        static int tick = 1;
        return tick;
    }
    else
    {
        static int tick = 2;
        return tick;
    }
}

int uses_counter_too(void)
{
    static int counter = 11;

    return counter;
}

typedef enum { NEG = -1, POS } signed_enum_t;
typedef enum { A0, A1 } unsigned_enum_t;
typedef unsigned char byte_t;
typedef int fixed_t;

signed_enum_t sgn = NEG;
unsigned_enum_t uns = A1;
byte_t bytes[3] = { 200, 1, 2 };
fixed_t fixeds[2] = { -5, 6 };
char *strings[2] = { "a", 0 };
