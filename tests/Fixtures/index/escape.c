#include "escape.h"

int shared_arr[4];
int shared_scalar;
int mode;

int scalar_plain;
int scalar_addr;
int arr_pure[8];
int arr_decay[8];
int arr_addr[8];
int arr_passed[8];
int arr_sizeof[8];
int arr2d[3][3];
point_t rec_pure;
point_t rec_copy_target;
point_t rec_addr;
alias_point_t rec_alias_pure;
point_t recs_pure[4];
point_t recs_addr[4];
node_t node_pure;
node_t node_inner_passed;
node_t node_inner_addr;
char *ptr;
struct node_s *struct_ptr;
struct node_s *struct_ptrs[2];
const point_t *typedef_ptr;
int (*row_ptr)[3];
callback_t handler;
callback_t handlers[2];
static int hidden[2];
static int file_static_pure[2];
int with_init[3] = { 1, 2, 3 };
int *points_into = arr_decay + 2;
int *points_at = &scalar_addr;

static void take(int *p) { *p = 1; }
static int first(const int *a) { return a[0]; }

int sum(int param, int *out, int array_param[])
{
    int local_scalar = param;
    int local_addr = 0;
    int local_pure[4];
    int local_passed[4];
    point_t local_rec;
    static int static_scalar;
    static int static_arr_passed[3];
    int i;

    for (i = 0; i < 4; i++)
        local_pure[i] = i;

    take(&local_addr);
    take(&scalar_addr);
    take(&arr_addr[2]);
    take(local_passed);
    take(static_arr_passed);
    take(&rec_addr.x);
    take(&recs_addr[1].y);
    take(&node_inner_addr.data[1]);
    take(node_inner_passed.data);

    first(arr_passed);
    ptr = (char *) (arr_decay + 1);

    arr_pure[local_scalar] = local_pure[2] + arr2d[1][2] + (int) sizeof(arr_sizeof);
    rec_pure.x = recs_pure[local_scalar].y;
    rec_copy_target = rec_pure;
    rec_alias_pure.y = node_pure.data[3] + node_pure.v;
    local_rec.x = 1;
    static_scalar += local_rec.x + array_param[0] + *out;
    handlers[0] = handler;
    hidden[0] = file_static_pure[1] = 1;
    shared_scalar = with_init[1] + mode;

    return local_scalar + static_scalar;
}

void unnamed_parameter(int, char *);

void unnamed_parameter(int, char *)
{
}
