// Pointers, structs and memory, run natively and as translated PHP over emulated memory by
// tests/Unit/Translate/MemorySemanticsTest.php. Globals and locals named m_* are the ones whose address is taken, which the real
// pipeline decides by escape analysis and the test environment by name. Functions named h_* are helpers, translated but not driven.

typedef struct
{
    signed char a;
    unsigned char b;
    short c;
    unsigned short d;
    int e;
    unsigned int f;
} rec_t;

struct node
{
    int value;
    struct node *next;
    short tag;
    unsigned char flag;
};

typedef struct
{
    rec_t items[3];
    int count;
} box_t;

// NB: What MemorySemanticsTest's layouts say, checked by the compiler
_Static_assert(sizeof(rec_t) == 16, "rec_t size");
_Static_assert(__builtin_offsetof(rec_t, c) == 2 && __builtin_offsetof(rec_t, d) == 4 && __builtin_offsetof(rec_t, e) == 8 && __builtin_offsetof(rec_t, f) == 12, "rec_t");
_Static_assert(sizeof(struct node) == 12 && __builtin_offsetof(struct node, next) == 4 && __builtin_offsetof(struct node, tag) == 8 && __builtin_offsetof(struct node, flag) == 10, "node");
_Static_assert(sizeof(box_t) == 52 && __builtin_offsetof(box_t, count) == 48, "box_t");

typedef struct
{
    int (*op)(int, int);
    int arg;
} ops_t;

_Static_assert(sizeof(ops_t) == 8 && __builtin_offsetof(ops_t, arg) == 4, "ops_t");

ops_t m_ops[3];
int (*g_op)(int, int);
int (*g_table_ops[3])(int, int);
void (*g_proc)(int);
int g_sink;

rec_t m_rec;
rec_t m_recs[4];
struct node m_nodes[5];
struct node *m_head;
box_t m_box;
int m_ints[16];
unsigned char m_bytes[32];
signed char m_sbytes[8];
short m_shorts[16];
unsigned short m_ushorts[8];
unsigned m_u[8];
int g_plain;
int g_table[8];

// ---- fields of every width and signedness

int rec_set(int a, int b)
{
    m_rec.a = a;
    m_rec.b = b;
    m_rec.c = a + b;
    m_rec.d = a * 3;
    m_rec.e = a * b;
    m_rec.f = a - b;

    return m_rec.a + m_rec.b * 3 + m_rec.c * 5 + m_rec.d * 7 + m_rec.e + m_rec.f;
}

int rec_read_back(int a)
{
    m_rec.a = a;
    m_rec.b = a;
    m_rec.c = a;
    m_rec.d = a;
    m_rec.e = a;
    m_rec.f = a;

    return (m_rec.a < 0) + (m_rec.b > 127) * 2 + (m_rec.c < 0) * 4 + (m_rec.d > 32767) * 8 + (m_rec.e < 0) * 16 + (m_rec.f > 2147483647) * 32;
}

int recs_index(int i, int v)
{
    m_recs[i & 3].e = v;
    m_recs[(i + 1) & 3].c = v;

    return m_recs[i & 3].e + m_recs[(i + 1) & 3].c + m_recs[(i + 2) & 3].b;
}

int box(int v)
{
    m_box.items[1].e = v;
    m_box.items[2].b = v;
    m_box.count = v + 1;

    return m_box.items[1].e + m_box.items[2].b + m_box.count + m_box.items[v & 1].a;
}

int rec_copy(int v)
{
    m_rec.e = v;
    m_rec.c = v + 1;
    m_recs[1] = m_rec;
    m_recs[2] = m_recs[1];

    return m_recs[2].e + m_recs[2].c;
}

// ---- pointers

int ptr_walk(int n)
{
    struct node *p;
    int s = 0;

    for (int i = 0; i < 5; i++)
    {
        m_nodes[i].value = i * n;
        m_nodes[i].next = i < 4 ? &m_nodes[i + 1] : 0;
        m_nodes[i].tag = i - n;
        m_nodes[i].flag = n + i;
    }

    m_head = &m_nodes[0];

    for (p = m_head; p; p = p->next)
        s += p->value + p->tag * 2 + p->flag;

    return s;
}

int ptr_arith(int n)
{
    int *p = &m_ints[2];

    p += n & 7;
    *p = n;
    p++;
    *p = n * 2;
    p -= 1;

    return *p + p[1] + m_ints[(n & 7) + 2] + (int) (p - m_ints);
}

int short_ptr(int v)
{
    short *p = m_shorts;
    int s = 0;

    for (int i = 0; i < 16; i++)
        *p++ = v + i * 1000;

    for (int i = 0; i < 16; i++)
        s += m_shorts[i];

    return s;
}

int ushort_ptr(int v)
{
    unsigned short *p = m_ushorts;
    int s = 0;

    for (int i = 0; i < 8; i++)
        *p++ = v * (i + 1);

    for (int i = 0; i < 8; i++)
        s += m_ushorts[i];

    return s;
}

int byte_walk(int v)
{
    unsigned char *b = m_bytes;
    signed char *c = m_sbytes;
    int s = 0;

    for (int i = 0; i < 8; i++)
    {
        *b++ = v + i * 37;
        *c++ = v - i * 41;
    }

    for (int i = 0; i < 8; i++)
        s += m_bytes[i] * (i + 1) + m_sbytes[i] * (i + 2);

    return s;
}

int cast_bytes(int v)
{
    unsigned char *b;

    for (int i = 0; i < 4; i++)
        m_ints[i] = v * 0x01010101 + i;

    b = (unsigned char *) m_ints;

    return b[0] + b[5] * 3 + b[13] * 5 + b[15];
}

int cast_word(int v)
{
    m_bytes[0] = v;
    m_bytes[1] = v >> 8;
    m_bytes[2] = v >> 16;
    m_bytes[3] = v >> 24;

    return *(int *) m_bytes;
}

/* A char buffer read and written as wider values at every offset: x86 does it, and so has to emulated memory */
int cast_unaligned(int v)
{
    int total = 0;

    for (int i = 0; i < 16; i++)
        m_bytes[i] = v * 7 + i * 29;

    for (int at = 0; at < 9; at++)
    {
        total += *(int *) (m_bytes + at);
        total ^= *(short *) (m_bytes + at) * 3;
        total += *(unsigned short *) (m_bytes + at + 1);
        total += *(unsigned int *) (m_bytes + at + 2) >> 3;
    }

    for (int at = 0; at < 4; at++)
    {
        *(int *) (m_bytes + at + 1) = total * (at + 3);
        total += m_bytes[at] + m_bytes[at + 4] + m_bytes[at + 5];
        *(short *) (m_bytes + at * 2 + 1) = total;
        total += (*(int *) (m_bytes + at + 1) = total + at) & 255;
        total += (*(unsigned short *) (m_bytes + at + 2) = total + 5);
    }

    return total + m_bytes[1] + m_bytes[2] * 3 + m_bytes[3] * 5 + m_bytes[4] * 7 + m_bytes[5] + m_bytes[8] + m_bytes[9];
}

int ptr_compare(int v)
{
    int *a = &m_ints[3];
    int *b = &m_ints[5];

    return (a < b) + (a == b) * 2 + (b > a) * 4 + (a != 0) * 8 + (a <= b) * 16 + (a >= b) * 32;
}

int ptr_null(int v)
{
    struct node *p = 0;

    if (!p)
        v++;

    p = &m_nodes[0];

    if (p)
        v += 2;

    return v;
}

int ptr_diff_sizes(int v)
{
    return (int) (&m_nodes[4] - &m_nodes[1]) * 100 + (int) (&m_shorts[9] - &m_shorts[2]) * 10 + (int) (&m_bytes[7] - &m_bytes[3]);
}

int h_sum_array(int *p, int n)
{
    int s = 0;

    while (n-- > 0)
        s += *p++;

    return s;
}

void h_swap(int *a, int *b)
{
    int t = *a;

    *a = *b;
    *b = t;
}

void h_set_rec(rec_t *r, int v)
{
    r->a = v;
    r->e = v * 2;
    r->c = v + 1;
}

int h_string_sum(const char *s)
{
    int t = 0;

    while (*s)
        t += *s++;

    return t;
}

// ---- locals whose address is taken

int swap_locals(int x, int y)
{
    int m_a = x;
    int m_b = y;

    h_swap(&m_a, &m_b);

    return m_a * 10 + m_b;
}

int local_array(int v)
{
    int m_arr[8];
    int s = 0;

    for (int i = 0; i < 8; i++)
        m_arr[i] = v + i;

    for (int i = 0; i < 8; i++)
        s += m_arr[i] * (i + 1);

    return s;
}

int local_sum(int v)
{
    int m_arr[4];

    m_arr[0] = v;
    m_arr[1] = v + 1;
    m_arr[2] = v * 2;
    m_arr[3] = -v;

    return h_sum_array(m_arr, 4);
}

int local_struct(int v)
{
    rec_t m_r;

    h_set_rec(&m_r, v);

    return m_r.a + m_r.e + m_r.c;
}

int param_address(int m_p, int m_q)
{
    h_swap(&m_p, &m_q);

    return m_p * 10 + m_q;
}

int nested_frames(int v)
{
    int m_x = v;
    int r = local_array(v);

    return m_x + r + local_struct(v + 1);
}

int local_init(int v)
{
    int m_a = v * 2;
    char m_c = (char) v;
    short m_s = (short) (v + 3);

    return m_a + m_c + m_s;
}

int early_return_frame(int m_v)
{
    int m_a = m_v;

    if (m_v > 10)
        return m_a + 1;

    h_swap(&m_a, &m_v);

    return m_a * 2 + m_v;
}

// ---- assignments to memory used as values, and compound assignments

int mem_assign_value(int v)
{
    int x;

    x = m_ints[1] = v;
    m_bytes[2] = x;

    return x + (m_shorts[3] = v * 2) + (m_bytes[4] = 300 + v) + (m_sbytes[1] = v) + (m_ushorts[2] = v * 70000);
}

int compound_mem(int v)
{
    m_ints[0] += v;
    m_ints[0] *= 3;
    m_bytes[0] += v;
    m_bytes[0] <<= 1;
    m_shorts[0] -= v;
    m_rec.d += v;
    m_rec.a++;
    ++m_rec.b;
    m_ints[1]--;
    m_u[1] += v;
    m_u[1] *= 3;

    return m_ints[0] + m_bytes[0] + m_shorts[0] + m_rec.d + m_rec.a + m_rec.b + m_ints[1] + (int) m_u[1];
}

int unsigned_mem(unsigned v)
{
    m_u[0] = v;
    m_u[1] = m_u[0] + 1;
    m_u[2] = m_u[0] * 7;

    return (int) (m_u[1] >> 3) + (int) (m_u[2] & 0xFFFF) + (m_u[0] < m_u[1]);
}

// ---- sizeof, plain tier 2 arrays beside memory

int sizeofs(int v)
{
    return sizeof(rec_t) + sizeof(struct node) * 10 + sizeof(m_ints) + sizeof(int) * 100 + sizeof(m_box) + sizeof m_rec.e + sizeof(m_nodes) / sizeof(m_nodes[0]);
}

int plain_beside(int v)
{
    g_table[v & 7] = v;
    m_ints[v & 7] = g_table[v & 7] + 1;

    return g_table[v & 7] * 100 + m_ints[v & 7];
}

// ---- strings

int string_literal(int v)
{
    return h_string_sum("hello") + h_string_sum("") * 1000 + v;
}

int string_index(int v)
{
    const char *s = "abcdef";

    return s[v & 3] + s[5];
}

// ---- increments of memory used as values

int incdec_values(int v)
{
    int s = 0;
    int *p = m_ints;
    unsigned char *b = m_bytes;
    short *h = m_shorts;
    struct node *n = m_nodes;

    m_ints[0] = v;
    m_ints[1] = v;
    m_bytes[0] = v;
    m_bytes[1] = 255;
    m_sbytes[0] = 127;
    m_shorts[0] = -32768;
    m_ushorts[0] = 65535;
    m_rec.e = v;
    m_rec.b = 0;

    s += m_ints[0]++;
    s += ++m_ints[0];
    s += m_ints[1]--;
    s += --m_ints[1];
    s += m_bytes[0]++ * 3;
    s += ++m_bytes[1] * 5;
    s += m_sbytes[0]++ * 7;
    s += m_shorts[0]-- * 11;
    s += ++m_ushorts[0] * 13;
    s += m_rec.e++;
    s += --m_rec.b;
    s += *p++;
    s += *p++ * 2;
    s += *++p;
    s += *b++;
    s += *b++ * 3;
    s += *h++;
    s += *--h * 2;
    s += (int) (n++ - m_nodes) * 100;
    s += (int) (++n - m_nodes) * 1000;
    s += (int) (p - m_ints) + (int) (b - m_bytes) * 10;

    return s + m_ints[0] + m_ints[1] + m_bytes[0] + m_sbytes[0] + m_shorts[0] + m_ushorts[0] + m_rec.e + m_rec.b;
}

int incdec_pointer_in_memory(int v)
{
    m_head = &m_nodes[0];
    m_head++;
    ++m_head;
    v += (int) (m_head - m_nodes) * 10;
    v += (int) (m_head++ - m_nodes);
    v += (int) (--m_head - m_nodes) * 100;

    return v;
}

// ---- function pointers

int h_fp_add(int a, int b)
{
    return a + b;
}

int h_fp_sub(int a, int b)
{
    return a - b;
}

int h_fp_mul(int a, int b)
{
    return a * b;
}

void h_fp_store(int v)
{
    g_sink += v;
}

int h_fp_apply(int (*f)(int, int), int a, int b)
{
    return f(a, b);
}

int fp_calls(int v)
{
    int (*f)(int, int) = h_fp_add;
    int r = 0;

    r += f(v, 3);
    f = &h_fp_sub;
    r += (*f)(v, 3) * 10;
    g_op = h_fp_mul;
    r += g_op(v, v) * 100;

    return r;
}

int fp_table(int v)
{
    int r = 0;

    g_table_ops[0] = h_fp_add;
    g_table_ops[1] = h_fp_sub;
    g_table_ops[2] = h_fp_mul;

    for (int i = 0; i < 3; i++)
        r += g_table_ops[i](v, i + 1) * (i + 7);

    return r + h_fp_apply(h_fp_sub, v, 100) + h_fp_apply(g_table_ops[2], v, 2);
}

int fp_void(int v)
{
    g_sink = 0;
    g_proc = h_fp_store;
    g_proc(v);
    g_proc(v + 1);
    (*g_proc)(v * 2);

    return g_sink;
}

int fp_compare(int v)
{
    int (*f)(int, int) = h_fp_sub;
    int r = 0;

    g_op = h_fp_mul;
    r += (f == h_fp_sub) + (f != 0) * 2 + (g_op == h_fp_mul) * 4 + (f == &h_fp_sub) * 8 + (f != h_fp_add) * 16;
    g_op = 0;
    r += (g_op == 0) * 32 + !g_op * 64;

    return r + v;
}

int fp_in_memory(int v)
{
    m_ops[0].op = h_fp_add;
    m_ops[0].arg = v;
    m_ops[1].op = h_fp_mul;
    m_ops[1].arg = v + 2;
    m_ops[2].op = 0;
    m_ops[2].arg = 9;

    int r = 0;

    for (int i = 0; i < 3; i++)
        if (m_ops[i].op)
            r += m_ops[i].op(m_ops[i].arg, i + 5) * (i + 1);
        else
            r -= 1000;

    return r;
}

// ---- structs held plain, copied to and from memory

rec_t g_plain_rec;
rec_t g_plain_recs[2];

int rec_plain_to_memory(int v)
{
    rec_t local;

    local.a = v;
    local.b = v + 1;
    local.c = v * 3;
    local.d = v * 5;
    local.e = v * 7;
    local.f = v * 9;
    m_recs[1] = local;

    return m_recs[1].a + m_recs[1].b * 3 + m_recs[1].c * 5 + m_recs[1].d * 7 + m_recs[1].e + m_recs[1].f;
}

int rec_memory_to_plain(int v)
{
    rec_t local;

    m_recs[2].a = v;
    m_recs[2].b = v + 2;
    m_recs[2].c = v * 11;
    m_recs[2].d = v * 13;
    m_recs[2].e = v * 17;
    m_recs[2].f = v * 19;
    local = m_recs[2];
    g_plain_rec = local;
    g_plain_rec.e++;

    return local.a + local.b * 3 + local.c * 5 + local.d * 7 + local.e + local.f + g_plain_rec.e;
}

int rec_plain_both(int v)
{
    rec_t x, y;

    x.a = v;
    x.b = 2;
    x.c = 3;
    x.d = 4;
    x.e = v;
    x.f = 6;
    y = x;
    x.e = 99;
    g_plain_recs[1] = y;

    return y.e + x.e + g_plain_recs[1].a;
}

int rec_pointer_to_plain(int v)
{
    rec_t *p = &m_recs[3];
    rec_t local;

    p->e = v;
    p->a = -v;
    local = *p;
    local.e += 5;
    *p = local;

    return local.e + p->e + p->a;
}

int rec_box_plain(int v)
{
    box_t local;

    m_box.items[0].e = v;
    m_box.items[2].c = v + 1;
    m_box.count = v + 2;
    local = m_box;
    local.items[1].e = 77;
    m_box = local;

    return local.items[0].e + local.items[2].c + local.count + m_box.items[1].e;
}

// ---- arrays in memory, with initialisers

int memory_array_init(int v)
{
    char m_name[] = "FLOOR7_2";
    char m_names[3][8] = {"ab", "cdefg", "x"};
    short m_s[4] = {1, -2, 3};
    int m_i[3] = {v == v, 5};
    int s = 0;

    for (int i = 0; i < 8; i++)
        s += m_name[i] * (i + 1);

    for (int i = 0; i < 3; i++)
        for (int j = 0; j < 8; j++)
            s += m_names[i][j] * (i * 8 + j + 1);

    for (int i = 0; i < 4; i++)
        s += m_s[i] * (i + 11);

    return s + m_i[0] + m_i[1] * 2 + m_i[2] * 3 + h_string_sum(m_name) + h_string_sum(m_names[1]);
}
