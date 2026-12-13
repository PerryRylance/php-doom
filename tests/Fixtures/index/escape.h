typedef struct { int x; int y; } point_t;
typedef struct node_s { int v; int data[4]; struct node_s *next; } node_t;
typedef int (*callback_t)(int);
typedef point_t alias_point_t;

extern int shared_arr[4];
extern int shared_scalar;
extern int mode;
