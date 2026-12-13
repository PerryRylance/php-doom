struct forward_s;

typedef struct { char c; int i; } padded_t;

struct tagged_s { short a; char b[3]; struct tagged_s *next; };

typedef struct { double d; char c; } double_t_;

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
