struct forward_s;

typedef struct { char c; int i; } padded_t;

struct tagged_s { short a; char b[3]; struct tagged_s *next; };

union both_u { char c[5]; int i; };

typedef struct
{
    int kind;
    union { int i; char c[3]; } u;
    struct inner_s { short x; short y; } named;
    padded_t padded;
    padded_t array[3];
    enum { FIRST, SECOND } which;
    void (*callback)(int);
} nested_t;

typedef struct { long long wide; char c; } wide_t;

typedef enum { E_NEG = -1, E_ZERO, E_ONE } signed_enum_t;
enum unsigned_enum_e { U_ZERO, U_ONE };
typedef unsigned char byte_t;
typedef int fixed_t_;
typedef void (*callback_fn_t)(int);
typedef int vec3_t[3];
typedef padded_t padded_alias_t;

typedef struct mixed_s
{
    signed char sc;
    unsigned char uc;
    char c;
    short s;
    unsigned short us;
    int i;
    unsigned int ui;
    long l;
    unsigned long ul;
    byte_t bytes[5];
    fixed_t_ grid[2][3];
    signed_enum_t se;
    enum unsigned_enum_e ue;
    struct tagged_s *ptr;
    callback_fn_t cb;
    void (*raw_cb)(void);
    char *str;
    vec3_t vec;
    padded_alias_t pads[2];
    nested_t nested;
    long long wide;
    union { int whole; short halves[2]; } overlay;
} mixed_t;

#define FIXTURE_BASE 40

enum counting_e { C_FIRST, C_SECOND, C_EXPLICIT = 10, C_AFTER, C_NEGATIVE = -5, C_NEXT, C_EXPRESSION = FIXTURE_BASE * 2 + 1, C_REFERS = C_SECOND + 100, C_BIG = 0x7fffffff };
typedef enum { false_, true_, false = 0, true = 1 } boolish_t;
enum { ANON_A = 3, ANON_B };
typedef enum { M_ONE = 1, M_TWO } typedefed_enum_t;
