// Small functions covering C's arithmetic, conversions and control flow, run natively and as translated PHP by
// tests/Unit/Translate/SemanticsTest.php. Each avoids what C leaves undefined (a division by zero, a shift by the width or more),
// because there is no right answer to compare then.

int abs(int);

enum { ALPHA = 3, BETA = -1, GAMMA = 100, DELTA };

int g_i;
unsigned g_u;
short g_s;
unsigned char g_uc;
double g_d;
int g_arr[8];
unsigned char g_bytes[4];

// ---- 32-bit signed

int add_i(int a, int b) { return a + b; }
int sub_i(int a, int b) { return a - b; }
int mul_i(int a, int b) { return a * b; }
int div_i(int a, int b) { return (b == 0 || (a == -2147483647 - 1 && b == -1)) ? 0 : a / b; }
int rem_i(int a, int b) { return (b == 0 || (a == -2147483647 - 1 && b == -1)) ? 0 : a % b; }
int neg_i(int a) { return -a; }
int not_i(int a) { return ~a; }
int and_i(int a, int b) { return a & b; }
int or_i(int a, int b) { return a | b; }
int xor_i(int a, int b) { return a ^ b; }
int shl_i(int a, int n) { return a << (n & 31); }
int shr_i(int a, int n) { return a >> (n & 31); }
int shl_const(int a) { return a << 16; }
int shr_const(int a) { return a >> 14; }
int add_const(int a) { return a + 1; }
int mask_sum(int a, int b) { return (a + b) & 0xff; }
int mask_mul(int a, int b) { return (a * b) & 0xffff; }
int mask_shl(int a, int n) { return (a << (n & 15)) & 0xff00; }
int abs_i(int a) { return abs(a); }
int abs_shr(int a) { return abs(a) >> 14; }

// ---- 32-bit unsigned

unsigned add_u(unsigned a, unsigned b) { return a + b; }
unsigned sub_u(unsigned a, unsigned b) { return a - b; }
unsigned mul_u(unsigned a, unsigned b) { return a * b; }
unsigned div_u(unsigned a, unsigned b) { return b == 0 ? 0 : a / b; }
unsigned rem_u(unsigned a, unsigned b) { return b == 0 ? 0 : a % b; }
unsigned neg_u(unsigned a) { return -a; }
unsigned not_u(unsigned a) { return ~a; }
unsigned and_u(unsigned a, unsigned b) { return a & b; }
unsigned xor_u(unsigned a, unsigned b) { return a ^ b; }
unsigned shl_u(unsigned a, unsigned n) { return a << (n & 31); }
unsigned shr_u(unsigned a, unsigned n) { return a >> (n & 31); }
unsigned shl_u_const(unsigned a) { return a << 3; }
unsigned long add_ul(unsigned long a, unsigned long b) { return a + b; }

// ---- mixing signedness: C converts the signed operand to unsigned

int lt_iu(int a, unsigned b) { return a < b; }
int ge_iu(int a, unsigned b) { return a >= b; }
int eq_iu(int a, unsigned b) { return a == b; }
unsigned add_iu(int a, unsigned b) { return a + b; }
unsigned mul_iu(int a, unsigned b) { return a * b; }
int div_iu(int a, unsigned b) { return b == 0 ? 0 : a / b; }

// ---- comparisons and logic

int lt_i(int a, int b) { return a < b; }
int le_i(int a, int b) { return a <= b; }
int gt_i(int a, int b) { return a > b; }
int ge_i(int a, int b) { return a >= b; }
int eq_i(int a, int b) { return a == b; }
int ne_i(int a, int b) { return a != b; }
int lt_u(unsigned a, unsigned b) { return a < b; }
int and_l(int a, int b) { return a && b; }
int or_l(int a, int b) { return a || b; }
int not_l(int a) { return !a; }
int not_not(int a) { return !!a; }
int tern(int a, int b) { return a < b ? a : b; }
int tern_nested(int a, int b) { return a < 0 ? -1 : a > b ? 1 : 0; }
int cmp_sum(int a, int b) { return a + b < a; }
int bool_arith(int a, int b) { return (a < b) + (a == b) * 2 + (a > b) * 4; }
int short_circuit(int a, int b) { return (a != 0 && 100 / a > b) ? 1 : 0; }

// ---- narrow types: arithmetic is done as int, and the result converted back

short add_s(short a, short b) { return a + b; }
short mul_s(short a, short b) { return a * b; }
short neg_s(short a) { return -a; }
unsigned short add_us(unsigned short a, unsigned short b) { return a + b; }
unsigned short mul_us(unsigned short a, unsigned short b) { return a * b; }
unsigned short sub_us(unsigned short a, unsigned short b) { return a - b; }
unsigned char add_uc(unsigned char a, unsigned char b) { return a + b; }
unsigned char sub_uc(unsigned char a, unsigned char b) { return a - b; }
unsigned char mul_uc(unsigned char a, unsigned char b) { return a * b; }
signed char add_sc(signed char a, signed char b) { return a + b; }
signed char neg_sc(signed char a) { return -a; }
char add_c(char a, char b) { return a + b; }
int uc_to_i(unsigned char a) { return a; }
int sc_to_i(signed char a) { return a; }
int c_to_i(char a) { return a; }
int s_to_i(short a) { return a; }
int us_to_i(unsigned short a) { return a; }
unsigned i_to_u(int a) { return a; }
int u_to_i(unsigned a) { return a; }
short i_to_s(int a) { return a; }
unsigned short i_to_us(int a) { return a; }
unsigned char i_to_uc(int a) { return a; }
signed char i_to_sc(int a) { return a; }
int cast_uc(int a) { return (unsigned char) a; }
int cast_sc(int a) { return (signed char) a; }
int cast_s(int a) { return (short) a; }
unsigned cast_u(int a) { return (unsigned) a; }
int cast_i(unsigned a) { return (int) a; }
int shift_uc(unsigned char a) { return a << 8; }
int promote_mix(unsigned char a, signed char b) { return a * b; }

// ---- 64-bit

long long add_ll(long long a, long long b) { return a + b; }
long long sub_ll(long long a, long long b) { return a - b; }
long long mul_ll(long long a, long long b) { return a * b; }
long long neg_ll(long long a) { return -a; }
long long shl_ll(long long a, int n) { return a << (n & 63); }
long long shr_ll(long long a, int n) { return a >> (n & 63); }
long long and_ll(long long a, long long b) { return a & b; }
int lt_ll(long long a, long long b) { return a < b; }
long long widen_mul(int a, int b) { return (long long) a * (long long) b; }
long long widen_u(unsigned a) { return a; }
int narrow_ll(long long a) { return (int) a; }
unsigned narrow_llu(long long a) { return (unsigned) a; }
int fixed_mul(int a, int b) { return ((long long) a * (long long) b) >> 16; }
long long widen_add(int a, int b) { return (long long) a + b; }
long long widen_sum3(int a, int b, int c) { return (long long) a * b + c; }
long long div_ll(long long a, long long b) { return (b == 0 || (a == (-9223372036854775807LL - 1) && b == -1)) ? 0 : a / b; }

// ---- compound assignment, increment, comma

int compound(int a, int b)
{
    a += b; a -= 3; a *= 7; a <<= 2; a >>= 1; a ^= b; a |= 1; a &= 0xFFFF0;
    return a;
}

int compound_div(int a, int b)
{
    if (b == 0) return 0;
    if (a == -2147483647 - 1 && b == -1) return 0;
    a /= b;
    a %= 1000;
    return a;
}

unsigned compound_u(unsigned a, unsigned b)
{
    a += b; a -= 3; a *= 7; a <<= 2; a >>= 1; a ^= b; a |= 1; a &= 0xFFFF0;
    return a;
}

short compound_s(short a, short b) { a += b; a *= 3; a >>= 1; return a; }
unsigned char compound_uc(unsigned char a, int b) { a += b; a <<= 1; a -= 1; return a; }
signed char compound_sc(signed char a, int b) { a *= b; a += 100; return a; }
int compound_mixed(int a, unsigned b) { a += b; return a; }
int compound_u_into_i(int a, unsigned b) { a *= b; return a; }
long long compound_ll(long long a, int b) { a += b; a *= 3; return a; }

int incdec(int a)
{
    int b = a++;
    int c = ++a;
    int d = a--;
    int e = --a;
    return b * 1000 + c * 100 + d * 10 + e + a;
}

unsigned char incdec_uc(unsigned char a) { a++; a++; --a; return a; }
short incdec_s(short a) { ++a; return a; }
int comma(int a, int b) { int c = (a++, b++, a + b); return c * 10 + a; }
int assign_chain(int a) { int b, c; b = c = a + 1; return b * 100 + c; }
int assign_value(int a) { int b; return (b = a * 2) + b; }
int post_in_expr(int a) { int b = a; return b++ + b++; }
int pre_in_expr(int a) { int b = a; return ++b + ++b; }

// ---- control flow

int sw(int a)
{
    switch (a)
    {
        case 0: return 10;
        case 1:
        case 2: return 20;
        case 5: a += 1;
        case 6: a += 2; break;
        case ALPHA: return 33;
        case BETA: return 44;
        default: return -1;
    }

    return a;
}

int loops(int n)
{
    int s = 0;

    for (int i = 0; i < n && i < 20; i++)
    {
        if (i == 3) continue;
        s += i;
        if (s > 50) break;
    }

    return s;
}

int while_loop(int n)
{
    int s = 0;
    int i = 0;

    while (i < n && i < 20)
    {
        i++;
        s += i * i;
    }

    return s;
}

int do_loop(int n)
{
    int s = 0;
    int i = 0;

    do { s += i; i += 3; } while (i < n && i < 30);

    return s;
}

int for_comma(int n)
{
    int i, j, s = 0;

    for (i = 0, j = 10; i < j && i < n; i++, j--)
        s += i * j;

    return s;
}

int for_empty(int n)
{
    int i = 0;

    for (;;)
    {
        if (i >= n || i >= 25) break;
        i += 2;
    }

    return i;
}

int continue_in_switch(int n)
{
    int s = 0;

    for (int i = 0; i < n && i < 10; i++)
    {
        switch (i & 3)
        {
            case 0: continue;
            case 1: s += 1; break;
            default: s += 10;
        }

        s += 100;
    }

    return s;
}

int nested_loops(int n)
{
    int s = 0;

    for (int i = 0; i < 5 && i < n; i++)
    {
        for (int j = 0; j < 5; j++)
        {
            if (j == 2) continue;
            if (j > i) break;
            s += i * 10 + j;
        }
    }

    return s;
}

int shadow(int a)
{
    int x = a;

    {
        int y = x * 2;
        x = y + 1;
    }

    {
        int y = x * 3;
        x = y - 1;
    }

    return x;
}

int early_return(int a)
{
    if (a < 0)
        return -1;
    else if (a == 0)
        return 0;

    if (a > 100) { return 100; }

    return a;
}

int uninitialised_then_set(int a)
{
    int b;
    if (a > 0) b = 1; else b = 2;
    return b;
}

int enums(int a) { return a + ALPHA + BETA + GAMMA + DELTA; }
int enum_cmp(int a) { return a == DELTA; }

// ---- globals

int bump(int a) { g_i = g_i + a; return g_i; }
unsigned bump_u(unsigned a) { g_u += a; return g_u; }
short bump_s(short a) { g_s += a; return g_s; }
unsigned char bump_uc(int a) { g_uc += a; g_uc++; return g_uc; }
int global_incdec(int a) { g_i++; ++g_i; g_i += a; return g_i--; }

int arrays(int i)
{
    g_arr[i & 7] = i;
    g_arr[(i + 1) & 7] += 2;
    g_bytes[i & 3]++;
    g_bytes[(i + 1) & 3] += 200;

    return g_arr[(i + 3) & 7] + g_arr[i & 7] * 10 + g_bytes[i & 3] + g_bytes[(i + 1) & 3];
}

int array_elem_chain(int i) { g_arr[i & 7] = g_arr[(i + 1) & 7] = i; return g_arr[0] + g_arr[1]; }

// ---- calls

int calls(int a, int b) { return add_i(a, b) * 2 + mul_i(a, 3); }
int call_nested(int a) { return add_i(add_i(a, a), add_i(a, 1)); }

// ---- floating point (double)

double add_d(double a, double b) { return a + b; }
double sub_d(double a, double b) { return a - b; }
double mul_d(double a, double b) { return a * b; }
double div_d(double a, double b) { return a / b; }
double neg_d(double a) { return -a; }
int lt_d(double a, double b) { return a < b; }
int eq_d(double a, double b) { return a == b; }
int ne_d(double a, double b) { return a != b; }
int truthy_d(double a) { return a ? 1 : 0; }
double i_to_d(int a) { return a; }
double u_to_d(unsigned a) { return a; }
double ll_to_d(long long a) { return a; }
// NB: Two operations in one expression would be done at 80 bits on the machine (x87) and 64 in PHP, so each is stored
double mix_d(int a, double b) { double t = a * b; return t + 1; }
double mix_u(unsigned a, double b) { return a + b; }
int d_to_i(double d) { if (d >= 2147483648.0 || d < -2147483648.0) return 0; return (int) d; }
unsigned d_to_u(double d) { if (d >= 4294967296.0 || d <= -1.0) return 0; return (unsigned) d; }
short d_to_s(double d) { if (d >= 2147483648.0 || d < -2147483648.0) return 0; return (short) (int) d; }
int fixed_div2(int a, int b)
{
    double c;

    if (b == 0) return 0;

    c = ((double) a) / ((double) b) * 65536;

    if (c >= 2147483648.0 || c < -2147483648.0)
        return 0;

    return (int) c;
}
double compound_d(double a, int b) { a += b; a *= 2; a -= 0.5; a /= 4; return a; }
int compound_d_to_i(int a, double b)
{
    if (b > 1e9 || b < -1e9 || a > 1000000000 || a < -1000000000) return 0;
    a += b;
    return a;
}
double ident_d(double a) { return a; }
double tern_d(int a, double b, double c) { return a ? b : c; }
double accumulate_d(int n) { double s = 0; for (int i = 0; i < n && i < 10; i++) s += i * 0.5; return s; }

// ---- goto

int goto_forward(int v)
{
    int r = 0;

    if (v > 5)
        goto big;

    r = 1;

    if (v < 0)
        goto done;

    r += 10;

big:
    r += 100;

done:
    return r + v;
}

int goto_loop(int v)
{
    int i = 0, s = 0;

again:
    s += i;
    i++;

    if (i < (v & 7))
        goto again;

    return s;
}

int goto_out_of_loops(int v)
{
    int i, j, s = 0;

    for (i = 0; i < 5; i++)
    {
        for (j = 0; j < 5; j++)
        {
            if (i * j == (v & 15))
                goto found;

            s++;
        }
    }

    s = -1;

found:
    return s;
}

int goto_out_of_switch(int v)
{
    switch (v & 3)
    {
        case 0:
            goto a;

        case 1:
            v += 10;
            break;

        default:
            goto b;
    }

    v += 1;

a:
    v += 100;

b:
    return v;
}

int goto_into_block(int v)
{
    int r = 0;

    if (v > 3)
        goto inner;

    r = 5;

    if (v > 0)
    {
        r += 1;
inner:
        r += v;
    }

    return r;
}

int goto_retry(int v)
{
    int n = 0;

retry:
    if (++n < 3)
    {
        v += n;
        goto retry;
    }

    return v * 10 + n;
}

// ---- plain arrays as locals

int local_array_zero(int v)
{
    int a[5] = {0};
    int s = 0;

    for (int i = 0; i < 5; i++)
        s += a[i] * 3;

    a[v & 3] = v;
    a[4] = v + 1;

    return s + a[0] + a[1] + a[2] + a[3] + a[4];
}

int local_array_init(int v)
{
    int a[4] = {1, 2, 3, v};
    int b[6] = {5, v};
    unsigned char c[4] = {255, 1};
    short d[3] = {-1, v, 3};
    int s = 0;

    for (int i = 0; i < 6; i++)
        s += b[i] * (i + 1);

    c[2] = v;
    c[1] += 255;
    d[0]--;

    return s + a[0] + a[3] * 7 + c[0] + c[1] * 3 + c[2] * 5 + c[3] + d[0] + d[1] * 3 + d[2];
}

int local_array_2d(int v)
{
    int g[3][4] = {{1, 2}, {3}, {v, v, v, v}};
    int s = 0;

    for (int i = 0; i < 3; i++)
        for (int j = 0; j < 4; j++)
            s += g[i][j] * (i * 4 + j + 1);

    g[1][2] = v;

    return s + g[1][2] + g[2][3];
}

int local_array_string(int v)
{
    char t[8] = "abc";
    char u[] = "xy";
    int s = 0;

    for (int i = 0; i < 8; i++)
        s += t[i] * (i + 1);

    return s + u[0] + u[1] + u[2] + (v & 1);
}

// ---- enums declared inside a function

int local_enum(int v)
{
    enum { A_ = 1, B_ = 4, C_, D_ = B_ * 3, E_ };
    int r = v & 3;

    if (r == 1)
        return v + C_;

    return D_ + A_ + r + E_ * 100;
}
