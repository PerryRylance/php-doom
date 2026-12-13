#include "types.h"

typedef struct { char tag; short value; } in_c_file_t;

in_c_file_t in_c_file;
padded_t padded;
nested_t nested;

int function_with_local_record(int x)
{
    union { char s[9]; int words[2]; } local;

    local.words[0] = x;

    return local.words[1];
}

enum { LOCAL_A = 100, LOCAL_B, LOCAL_C = LOCAL_B * 2 };

int uses_enums(void)
{
    return LOCAL_A + C_FIRST;
}
