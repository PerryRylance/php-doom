# Conventions

Decisions that the rest of the project is built on. Change one of these deliberately, and update this file in the same change.

## Target ABI: i386 (ILP32)

The translated game runs on an *emulated* 32-bit little-endian machine, regardless of the host. Everything that depends on type sizes uses that machine's ABI:

| Type                    | Size | Notes                                              |
|-------------------------|------|----------------------------------------------------|
| `char`                  | 1    | signed on i386                                     |
| `short`                 | 2    |                                                    |
| `int`, `long`, pointers | 4    | `long` is 4, not 8                                 |
| `long long`, `double`   | 8    | aligned to **4** inside structs (i386 SysV rule)   |

Clang target: `--target=i386-linux-gnu` (equivalent to `-m32` on an x86_64 host).

This target is used for all of the following, and they must never disagree:

- the clang JSON ASTs (`scripts/generate-asts.sh`)
- the struct layouts taken from clang (sizes and offsets)
- the memory model (a pointer is one 4-byte word in emulated memory)
- the native reference build used for differential testing

### Why 32-bit

The linuxdoom source assumes `sizeof(int) == sizeof(void *) == sizeof(long)`. For example:

- `p_saveg.c`: `save_p += (4 - ((int) save_p & 3)) & 3`
- `z_zone.c`: `(unsigned)block->user < 0x100`
- `info.h`: `state_t` uses `long` fields
- `patches/prep-doom.patch` already removes the `(int)"string"` entries from the defaults table for the same reason

On ILP32 this code is correct as written. On LP64 each of these would be a source edit that the patch has to carry. Pointers are also one word, the same width as `int`, `fixed_t` and `angle_t`, which keeps the memory model simple.

### Consequences

- Never add explicit include paths such as `-I/usr/include/x86_64-linux-gnu`. Clang selects the multiarch directory from the target, and a hardcoded 64-bit one would produce wrong layouts.
- The build machine needs 32-bit libc headers: `gcc-multilib` on Debian/Ubuntu (this also provides `libc6-dev-i386` and the 32-bit kernel `asm/` headers; `libc6-dev-i386` alone is not enough). Headers are enough for the AST dump. The reference build will also need to link, which is a later step.
- Don't compute struct layout in PHP. Take it from clang for this target, so the double/long long 4-byte alignment rule above is applied for us.
- Arithmetic on `int`, `long`, `unsigned` and `angle_t` must wrap at 32 bits in translated code, because PHP ints are 64-bit.

## Where variables live

Every C variable has one of three homes. Which one is decided per variable by a whole-program analysis of the AST, not by hand.

The question that decides it is: **can a pointer to this object ever exist?** A plain PHP value or array has no address, so anything whose address is taken, or that decays to a pointer, must live in emulated memory.

| Tier | What | Lives in |
|---|---|---|
| 1 | Scalars whose address is never taken. A scalar is an integer, enum, `boolean`, pointer or function pointer. | a plain PHP variable (globals: `$GLOBALS`, see below) |
| 2 | Arrays and structs that **never escape**: only ever reached by direct indexing or member access (`table[i]`, `s.field`) | a plain PHP array |
| 3 | Everything that escapes: any scalar with `&x` taken; any array or struct that has `&x`/`&a[i]` taken or decays to a pointer (assigned to a pointer, passed to a function, `memcpy`, pointer arithmetic); everything from `Z_Malloc`/`malloc`; string literals | the emulated memory |

Notes:

- A pointer is just an int (an address in emulated memory), a function pointer is an index into a function table, and `NULL` is `0`. The *elements* of a tier 2 array may be pointers.
- Escaping is decided program-wide: a variable that has its address taken in *any* translation unit is tier 3 in *all* of them.
- Static locals are treated as globals.
- The analysis must be conservative. Anything it does not recognise as plain indexing or member access counts as escaping. A variable wrongly placed in tier 2 would silently break pointer semantics, whereas a variable wrongly placed in tier 3 is only slower.
- Tier 2 is an optimisation as much as a rule. How much it gains depends on the memory representation chosen in the memory-model phase: if memory is a PHP int array the gain is small, if it is a string read with `unpack` the gain is large.
- Assigning a struct is a copy: PHP's array value semantics for tier 2, a memory copy for tier 3. No function takes or returns a struct by value, so no by-value calling convention is needed.
- Tier 3 locals (arrays, structs, address-taken scalars) live in an emulated stack frame, allocated only by functions that have such locals.
- Heap allocation is a small part of tier 3: 64 `Z_Malloc` calls in 42 functions, 40 `Z_ChangeTag`, 23 `Z_Free`, and 18 `malloc` in 9 functions (mostly startup and platform code). Most of tier 3 is static data that has its address taken. Alloc/free alone is *not* a sufficient test.

### Measured on linuxdoom (i386 ASTs; by declaration, merged by name)

Scalars:

| | tier 1 (plain PHP variable) | tier 3 (address taken) |
|---|---|---|
| globals | 591 | 39 |
| locals | 1416 | 13 |

The 39 address-taken globals are mostly the `defaults[]` table in `m_misc.c` (`key_*`, `mouse*`, `joyb*`, volumes) plus HUD/status-bar flags such as `message_on` and `st_armson`. The 13 address-taken locals are mostly out-parameters (`sep`/`pitch`/`volume` in `s_sound.c`, `Z_Init.size`, `M_LoadDefaults.parm`) and some platform-layer ones that we hand-write.

Arrays and structs:

| | tier 2 (never escapes) | tier 3 (escapes) |
|---|---|---|
| global arrays of scalars | 93 | 62 |
| global arrays of structs | 9 | 41 |
| global structs | 3 | 41 |
| local arrays of scalars | 9 | 35 |
| local structs | 2 | 31 |

- Tier 2 globals include the hot lookup tables `finetangent`, `tantoangle`, `rndtable`, `viewangletox`, `gammatable`, `ylookup`, `columnofs` and `scantokey`, plus `screens` (an array of pointers) and `playeringame`.
- About 144 globals escape without any allocation: `states` and `mobjinfo` (`mobj->state = &states[i]`), `players`, `drawsegs`, `vissprites`, the renderer's `floorclip`/`ceilingclip`/`openings`, and `finesine` (because `finecosine` is `finesine + FINEANGLES/4`).
- Most locals escape because they are passed to functions as pointers (`char buf[..]` and the like).

The scan is approximate: counts are by declaration, header-declared globals are merged by name, and escape detection only recognises the common AST shapes. The prototypes are `docs/prototypes/variable-classes.php` and `docs/prototypes/escape-analysis.php` (run them as described in their headers, through Docker). Step 7 of `WORKING-PLAN.md` turns the analysis into a proper part of the declaration index.

## Globals

C globals are declared at the top level of the generated PHP and accessed through `$GLOBALS`, with keys that are constants, not string literals.

- The keys live in a generated class of constants, e.g. `final class G { const DC_X = 'dc_x'; ... }`, used as `$GLOBALS[G::DC_X]`. A class (rather than namespaced constants) so that `ReflectionClass::getConstants()` enumerates them, which the symbol cross-check below needs.
- `global $x;` inside each function is **not** used: it re-binds every global on every call.
- File-local statics get a file prefix in their key (e.g. `plr` exists as a static in both `am_map.c` and `hu_stuff.c`). Non-static names are used as they are.
- C library functions we have to provide (`strlen`, `memcpy`, ...) live in a namespace. Doom's own 715 function names have no case-insensitive collisions (PHP function names are case-insensitive) and no clashes with PHP built-ins.
- The generated key list is cross-checked against the C: compile the i386 objects and compare the global data symbols from `nm` (ignoring compiler-generated `.str`/`.L` symbols; static locals appear as `fn.var`; lowercase type letters mark file-local statics). Any difference fails the build.
- Generated code may switch to literal string keys later if profiling shows the constant lookup matters. The constant's value is the same string, so that is an emitter option, not a redesign.

Why `$GLOBALS` with constants: measured on PHP 8.5 (5M calls, noisy, indicative only), `global $x` costs about 23 ns per variable per call, while `$GLOBALS['x']` and static properties do not rebind. A constant key from another file costs about 2-3 ns more per access than a literal, because it is a runtime constant lookup. At Doom's scale that is negligible (100k global accesses per frame would be about 0.3 ms of a 28 ms frame), and per-pixel loops work on locals.

## Reduced AST (`build/index/`)

`composer reduce` turns the raw clang ASTs (`build/ast/`, about 580 MB) into the small artefacts everything else works from. It reads one translation unit at a time (peak about 162 MB) and its output is byte-for-byte identical from run to run.

| Artefact | Holds |
|---|---|
| `declarations.json` | the project's top-level declarations, deduped across translation units (2,712 of 24,454 seen). Function definitions have no body (`hasBody: true`) and variables with an initialiser have none |
| `functions/<file>/<name>.json` | one function definition: parameters and body (715) |
| `initialisers/<file>/<name>.json` | one variable with its initialiser (235) |

What a consumer can rely on:

- **Identity.** Every declaration's `id` is its stable identity, `<file>:<offset>:<kind>:<name>`, e.g. `external/doom/linuxdoom-1.10/m_fixed.h:924:TypedefDecl:fixed_t`. It is the same in every translation unit. Clang's own ids are heap addresses that differ per unit and per run, so none survive: every `id`, `typeAliasDeclId`, `referencedDecl.id`, `ownedTagDecl.id`, `decl.id`, `parentDeclContextId` and so on has been rewritten to a stable identity. Nodes that aren't declarations (statements, types) have no `id`.
  - Declarations a macro generates from one use get `#1`, `#2`, ... in the order clang wrote them.
  - Where macro pasting (`##`) created the name, the identity uses where the macro was *used*: `<scratch space>@<file>:<offset>`.
  - Clang's implicit built-ins have no location. They are `<implicit>:<kind>:<name>`, and a nested one is `<parent>/<implicit#n>:<kind>:<name>`. Clang also makes an implicit declaration of library functions it knows (e.g. `fopen`) at the location of the first real one, marked `:implicit`.
  - Labels are `<function>/LabelDecl:<name>`.
- **Locations.** Clang only writes `file` when it changes and `line` when either changes. Every location here has an explicit `line`. A top-level declaration has an explicit `file`. A location nested inside one has `file` only if it is a *different* file, so a missing `file` means "same file as the enclosing top-level declaration". Keys are always in the order `offset`, `file`, `line`, `col`, `tokLen`. Macro locations are `{spellingLoc, expansionLoc}`: where the text is spelled and where it was used. Include stacks are dropped.
- **Ordering and the project's own code.** Whether a declaration is the project's is decided by where it was used (the expansion, for macros). `declarations.json` is ordered by that file and offset.
- **`previousDecl` is only on functions and initialisers.** Whether a redeclaration links back to an earlier one depends on which headers a translation unit included first, so it would make the same declaration differ between units. Names say what is one entity: external linkage is program-wide, internal is name plus file.
- **Partly initialised arrays.** Clang names a node's array of children after the label of its first child. For a partly initialised array that is the implicit zero filler, so the filler *and the explicit initialisers* are under `array_filler` and there is no `inner`: anything reading only `inner` silently loses the values. Here the filler is `arrayFiller` and the initialisers are `inner`, as everywhere else.
- **System headers aren't kept**, and a reference to one (a call to `fopen`, a use of `size_t`) refers to an identity that isn't in `declarations.json`. The reference object carries the kind, name and type inline, which is what we've needed so far. Keeping the referenced closure is deferred until a consumer needs more.
- **Loud failure.** The reducer throws rather than guess if clang writes a key it doesn't know holds nodes or ids (so a different clang version can't produce a quietly wrong reduction), or if two declarations get the same identity.

Validated against the real source: for all 207,750 named declarations, the source file read at the resolved file and offset contains the declaration's name, and the resolved line is the line of that offset (`docs/prototypes/reduce-validation.php`).

## Variable index (`build/index/variables.json`)

`composer index` reads the reduced artefacts, one function body or initialiser at a time (75 MB peak), and writes one entry per variable: `key`, `name`, `scope`, `function`, `type`, `shape`, `tier` and `reasons`. It is the single place that decides which of the three homes a variable has.

- **Scope** is `global` (external linkage: one variable program-wide, however many files declare it, keyed by name), `file-static` (keyed `<file>::<name>`, so the `static` `rcsid`s and the two `plr`s are different variables), `static-local`, `local` or `parameter`. Locals are keyed by their stable identity, as the same name is reused within a function.
- **Shape** is `scalar` (integer, enum, pointer, function pointer, and so an array parameter), `array-of-scalars`, `array-of-records` or `record`, worked out through typedefs.
- **Tier** follows "Where variables live": 1 for a scalar that doesn't escape, 2 for another shape that doesn't escape, 3 for anything that does. `reasons` says where, e.g. `address taken in M_NewGame`, `decays to a pointer in R_ClearDrawSegs`, `used as a whole in the initialiser of NewDef`. An escape in any translation unit counts everywhere.
- **The rule is conservative by construction.** An array is only left alone where it is directly indexed, a struct only where it is directly accessed, copied or assigned; every other use counts as an escape. `sizeof` is not a use. Initialisers are analysed as well as bodies (`finecosine = finesine + FINEANGLES/4` is what makes `finesine` tier 3).
- Unnamed parameters are left out, as nothing can refer to them. Variables from system headers are not indexed.

Measured on linuxdoom (these supersede the approximate prototype counts above):

| | scalars, tier 1 / 3 | arrays of scalars, 2 / 3 | arrays of structs, 2 / 3 | structs, 2 / 3 |
|---|---|---|---|---|
| globals (incl. file-static and static locals) | 597 / 42 | 156 / 62 | 6 / 43 | 3 / 39 |
| locals | 1,420 / 17 | 7 / 36 | n/a | 2 / 27 |
| parameters | 852 / 1 | | | |

The 63 extra tier 2 global arrays over the prototype are the per-file `static const char rcsid[]`, which the prototype merged by name.

## Memory representation (tier 3)

Measured in step 11 (`benchmarks/memory/`, raw output in `benchmarks/memory/results.txt`): eight ways of holding the emulated memory, each running the operations Doom does hot (byte and 32-bit reads and writes, 16-bit reads, unaligned reads, a column-drawer loop, a thinker-style struct update, bulk copy and fill, and an accessor wrapped in a function), under no opcache, opcache and the JIT. The generated code for each is inlined expressions in a loop, as the translator would emit. All of them agree on every result and the final memory.

**Recommendation: one packed PHP array of signed 32-bit words**, reached through a function-local reference. Under the JIT (ns per operation):

| | bytes in an array | **words in an array** | FFI buffer | string |
|---|---|---|---|---|
| 8-bit read / write | 2.6 / 8.2 | **2.6 / 12** | 7.6 / 21 | 7.7 / 18 |
| 16-bit read | 3.5 | **2.9** | 23 | 15 |
| 32-bit read / write | 7.1 / 31 | **2.4 / 8.1** | 8.2 / 21 | 31 / 60 |
| unaligned 32-bit read | 6.2 | **5.7** | 31 | 25 |
| column drawer, per pixel | **10.5** | 15.2 | 32 | 27 |
| 9-access struct update (per access) | 88 | **3.1** | 12 | 36 |
| bulk copy, per byte | 1,190 (`array_splice`) | 2.2 (a word loop) | **0.05** | 18 |
| resident memory for 8 MB | 129 MB | **33 MB** | 9 MB | 9 MB |

Why:

- **The JIT changes everything.** Without it, the arrays and the FFI buffer are within 2x of each other and a string is not far behind. With it a packed array's element access is compiled almost to a memory load, which neither `unpack` on a string nor an FFI handler can match. We will run under the JIT, so the JIT numbers decide.
- **Words, not bytes.** Nearly everything Doom's game logic touches is a 32-bit field (ints, `fixed_t`, pointers as addresses), and 32-bit access on a byte array is four loads, a shift and a sign fix. Words cost 1.5x on a byte *write* (a read-modify-write) and 1.4x on the column drawer, which is still about 15 ns a pixel, and they use a quarter of the memory.
- **Strings lose** on every operation that matters: `unpack` allocates an array per read, and a write has to assign byte by byte to stay in place (`substr_replace` copies the whole string).
- **`SplFixedArray` is slower than a plain array** on almost everything, which was a surprise, so there is no case for it.
- **FFI wins only at bulk operations**, where `FFI::memcpy` is about 40x faster than a word loop. Bulk copies are rare and small enough (a screen is 16,000 words, about 35 us) that the loop is fine. FFI would still be useful at the edge, for handing the screen to X11, which is hand-written platform code anyway.
- **`array_splice` is a trap:** it renumbers the whole array, so a 64 KB copy costs 70 ms. Bulk operations are word loops.

How the generated code reaches the array matters as much as which array:

- **In a loop, a local reference is 3 to 10x faster** than `Mem::$M[...]` or `$GLOBALS['M'][...]` (2.6 ns against 10 and 30 for a byte read).
- **Binding it costs per call,** so the cheapest way matters: `global $M;` is 6 ns over the call floor, `$M = &$GLOBALS['M']` 15 ns, and a static property read with no binding is 9 ns but slower in a loop. (Passing `array &$M` as a parameter is free, but adds an argument to every signature and every function-table call, so is not worth it.) A function that touches memory once or twice can read the static property directly; with five accesses, binding wins by 18 ns.
- **Rule for the emitter:** a function that accesses the memory binds it once with `global $M;` and uses `$M[...]` throughout. `global` is fine here, even though we chose `$GLOBALS[G::X]` for C globals, because this is one variable, accessed far more than any other.
- **Never copy the array into a local** (`$M = $GLOBALS['M']`): a write would copy all 2 million elements.

Details the model has to respect (step 12): cells hold *signed* 32-bit values, so every write canonicalises with `($v << 32) >> 32`; an unsigned read masks with `& 0xFFFFFFFF`; byte and 16-bit writes are a read-modify-write of the cell; an unaligned 32-bit access spans two cells; bulk copies are loops (word-wise when aligned, byte-wise otherwise, and direction-aware for `memmove`).

### The memory model (`includes/Memory/`)

- **`Memory`** is the flat memory: a little-endian, byte-addressed space held as the packed word array, which is also the global `$M`. Its methods (`read8u`/`read8s`/`read16u`/`read16s`/`read32s`/`read32u`, `write8`/`write16`/`write32`, `readBytes`/`writeBytes`, `readCString`, `strlen`, `memcpy`/`memmove`/`memset`/`memcmp`) work at any alignment and are *checked*: a null dereference, a read past the end, an unterminated string and the like throw `MemoryException`. They are what the translated libc functions and the platform code use. Constructing a `Memory` rebinds `$M`, so one is live at a time.
- **`Access`** spells the same operations as PHP for the emitter to inline, in the forms that were measured: `global $M;` once per function, then `$M[$p >> 2]` and friends. There are aligned forms (a field at a known offset in an aligned struct) and `Any` forms (a pointer that came from a cast). It brackets any expression it is given, and insists on a plain variable or number where the address is used more than once. Generated code is *not* checked, which is the speed, so a bad pointer in translated code reads or writes the wrong word instead of throwing. A debugging mode that emits checked calls is a later option.
- **`Layout`** is the address space: a 4 KB guard page so NULL and small offsets from it are caught, then the data segment, a 256 KB stack (emulated frames for locals that need an address, growing down from `stackTop`) and a heap of 8 MB (Doom's 6 MB zone is one allocation from it, with 2 MB over). The boundaries are multiples of 16. About 8.6 MB is 2.2 million words, so about 35 MB of PHP memory.
- **`DataSegment`** is built at translation time: it reserves addresses for the tier 3 globals and string literals (interned, NUL-terminated, so a literal has one address), records their initial bytes, and produces the image that is loaded at the guard page when the program starts. Because addresses are final, the translator writes them into the emitted code as constants.
- **`BumpAllocator`** is `malloc` for the few places Doom calls it directly. It never reuses memory, so `free` does nothing and everything it returns is still zero (so `calloc` needs nothing extra). It returns 0 when it runs out, as `malloc` does. Doom's own memory comes from its zone allocator, which is translated like the rest and runs on one big allocation from this.
- **Testing:** `Memory` and every form in `Access` are checked, for every address and a spread of awkward values (negative, 255/256, 0x7FFFFFFF/0x80000000, wider than 32 bits), against `ByteModel`, a byte array that assembles multi-byte values one byte at a time and shares none of their tricks. Every test also checks that cells stay within signed 32 bits. I broke the code four ways on purpose to confirm the tests notice.
- Measured: `writeBytes` 20 ms per MB (a whole WAD is well under 100 ms), `memmove` 0.3 ms per 64 KB under the JIT.

## Struct layouts (`build/index/layouts.json`)

`composer layout` asks clang for the size, alignment and every field's offset and size, for every struct and union in the declaration index (86 of them: 87 records less forward declarations, plus nested ones). Nothing about layout is computed by us, and nothing is guessed: on i386 a `double` or `long long` inside a struct is 4-byte aligned, which a hand-written alignment rule would get wrong for anyone used to x86-64.

How: `ProbeGenerator` writes C files of `enum { phpdoom_3_size = sizeof(foo_t) }; enum { phpdoom_3_0_offset = __builtin_offsetof(foo_t, bar) };`, clang compiles them with `-ast-dump=json`, and `Layouter` reads the evaluated `ConstantExpr` values back. A field that doesn't exist is a compile error, not a missing number.

- One entry per record: `id` (the record's stable identity), `type` (how C names it), `kind`, `size`, `align`, `aliases` (the typedefs that are other names for it, so `mobj_t` finds `struct mobj_s`) and `fields` with `name`, `offset`, `size`, `type`. Nested records have their own entries.
- A field's `type` is one of `int` (`width`, `signed`), `pointer` (function pointers too: an unsigned 4-byte address), `record` (the `id` of another layout) or `array` (`count`, `of`; a multi-dimensional array is an array of arrays). It is worked out from how the type is spelled, following typedefs (`TypeResolver`); only the signedness is asked of clang, as `((__typeof__(x)) -1) < 0`, because an enum is unsigned unless one of its enumerators is negative. Floating point and incomplete arrays are errors, and so is a type from a system header that we don't keep.
- `type` is the C spelling used to ask: `struct tag` for a tagged record, the typedef's name for an anonymous one, and `__typeof__(((outer *) 0)->field)` for an unnamed record nested in another. Something that can be named no way at all is an error.
- A record defined in a header is probed from one file that includes all of them. One defined in a `.c` file is only visible inside that file, so its probe includes the `.c` file and asks at the end.
- Bit-fields are an error, because `offsetof` can't measure them. Doom has none.
- The probes use the same flags as the ASTs (`scripts/clang-flags.sh`), so the two can't disagree about the target or the defines.
- **Not covered: records declared inside a function**, which can't be named from outside. There are two: `InitExpand2` (`i_video.c`, platform code we hand-write) and `W_CheckNumForName` (`w_wad.c`, a 9-byte/two-int union used to compare lump names). The command lists them. The second is simple enough to translate directly when `w_wad` is done.

### The struct codec (`includes/Struct/`)

`Layouts::load('build/index/layouts.json')` answers translation-time questions: `sizeof('mobj_t')`, `offsetof('mobj_t', 'state')`, `offsetof('player_t', 'psprites[1].sx')`, `typeAt(...)`. These are checked against clang's own `__builtin_offsetof` for paths through arrays and nested structs.

`StructCodec` turns whole structs into PHP values and back: `decodeBytes($record, $string, $offset)`, `encodeBytes($record, $value, $into)`, and `read`/`write` against a `Memory`. It is for the paths that aren't hot: tests, debugging, the initial memory image (step 17) and WAD structs. Translated code reading one field uses the offset and `Memory\Access`, not this.

- **Plain arrays, not objects.** A struct is an array of its fields by name, an array is a list (a multi-dimensional one a list of lists), an integer is an int already signed or unsigned as its type says, a pointer is its address, and a union is an array of all its members over the same bytes.
- **Decoding is one `unpack`** per record, with a format string made from the layout (`x`/`X` to position, runs of integers read together).
- **Encoding takes any subset of the fields** and leaves the rest of the bytes (or memory) alone, so a struct can be filled in a piece at a time. Padding is zero in a fresh buffer. Values that fit either the signed or unsigned range of a field are accepted, as in C; anything outside, a wrong shape, an unknown field or an out-of-range index is an `InvalidArgumentException` naming where.
- Needs a little-endian host (`unpack`'s `s`, `l` and `q` are in machine order); the constructor checks.

**Measured (step 14, `benchmarks/struct/`, PHP 8.5, 1,000 `mobj_t` and 2,000 `seg_t`, same checksums from every variant):**

| ns | think (per mobj per tic) | walk (per seg, two vertexes) |
|---|---|---|
| plain PHP arrays (tier 2 ceiling), JIT | 56 | 50 |
| inline offsets into `$M` (`Access`), JIT | 26 | 9.5 |
| struct codec, JIT | 16,400 | 3,800 |
| plain arrays / inline / codec, no JIT | 136 / 185 / 29,100 | 123 / 105 / 6,400 |

The codec is two to three orders of magnitude slower than inline access, because it builds a whole nested array per read and a closure-driven walk per write. It is not a candidate for anything per-tic. **Decision: translated code never goes through the codec.** The emitter turns `mo->momx` into a constant offset from `Layouts::offsetof` and inlines `Access::read32s('$p + 72')`, which under the JIT beats even plain PHP arrays. The codec stays for bulk, cold and test use (WAD lump structs read once, the initial memory image, debugging, assertions).

### The generated structs (`build/php/Structs.php`, `composer emit`)

One `final class` per struct or union (86), in namespace `Doom`, holding integer constants: `SIZEOF`, `ALIGNOF`, an offset per field named for the field in capitals (`mobj_s::MOMX` = 72), and for an array field `<FIELD>_COUNT` and `<FIELD>_STRIDE` for the outermost dimension, `_COUNT_2`/`_STRIDE_2` for the next. A union has every member at 0. They are typed `const int`, so PHPStan sees them, and `composer analyse:built` passes on the result.

- **No instances, no per-struct PHP shape for memory.** Per the step 14 measurements, a struct in memory is accessed inline at `address + offset`, so the class is only the names for those numbers. A tier 2 struct (never escapes) is a plain array keyed by field name and needs no class.
- **Names are C's**: the tag if there is one (`mobj_s`, which `mobj_t` also names), else the typedef (`ticcmd_t`); an unnamed nested record is `<parent>_<field>` (`intercept_t_d`). `StructNames::named('mobj_t')` maps any C name to the class. Two different structs with one name get the file as a prefix: `anim_t` is a private typedef in both `p_spec.c` and `wi_stuff.c`, so they are `p_spec_anim_t` and `wi_stuff_anim_t`. PHP class names are case-insensitive, and a clash on that is an error.
- **Collisions are errors, not overwrites**: two fields that would make one constant (`x` and `X`, or `a_count` next to an array `a`), a field called `sizeof`/`alignof`, or one called `class` (PHP forbids that constant name).
- **Ambiguous C names are refused, not guessed.** `Layouts::find('anim_t')` throws and lists the ids; look up by id. `TypeResolver` likewise refuses a field whose type is such a name. (This was found while writing the emitter: the old code let the later `anim_t` silently win.)

### Enums and typedefs (`build/index/enums.json`, `build/php/Enums.php`)

`composer enums` has clang evaluate every enumerator (1,689 in 52 enums), the same way as the layouts: `enum { phpdoom_7_3 = S_TROO_RUN1 };` is compiled and the `ConstantExpr` read back. The AST can't be used directly, because it only carries a value where the C wrote one (51 of the 1,689); `A, B, C = 10, D` has none for A, B or D. Clang also does the macros (`X = FOO * 2`), references to other enumerators and negatives. Checked against known Doom values: `NUMSTATES` 967, `NUMMOBJTYPES` 137, `NUMSFX` 109, `NUMSPRITES` 138.

`composer emit` writes each enumerator as `const NAME = value;` in namespace `Doom` (`const`, not `define()`: PHPStan sees it and opcache inlines it), grouped by enum in a commented block.

- An enum in a header is probed from one file that includes every header our code includes, **in an order clang's `-MM` reports for the C files** (Doom's headers aren't self-contained: `p_spec.h` needs `line_t` from `r_defs.h`, and the index is sorted, not in include order). An enum in a `.c` file is probed by a file that includes the `.c`.
- The same enumerator name twice (legal in C for private enums in two files) is an error when the stage runs, because the output has one namespace. None in Doom today.
- **`true` and `false` can't be PHP constant names.** Doom's `boolean` has them, so they are left out of `Enums.php` (with a comment saying so) and the translator writes their value, `1` and `0`, inline wherever C used them. That is also what C means by them, an int, where PHP's `true` would be a bool.
- **Typedefs emit nothing.** PHP has no typedefs, and the translator takes types from clang's own `qualType` and canonical types on every expression, which is what decides wrapping and signedness (step 21). The index and `TypeResolver` already see through them where a layout needs it.

Checked against sizes known independently of clang (`docs/prototypes/layout-validation.php`): all the WAD lump structs (`mapvertex_t` 4, `maplinedef_t` 14, `mapsector_t` 26, `mapthing_t` 10, ...), `state_t` 28, `lumpinfo_t` 20, `ticcmd_t` 8.

## Globals' initial values (`composer objects`, `composer data`)

Each global's starting value is not worked out from the C initialiser. `composer objects` compiles Doom's own 62 files to i386 objects (`clang -c -fdata-sections -fno-common`, so every variable has a section of its own), `ElfObject` reads their data sections, symbols and relocations, and the compiler's own answer is the data. That covers designated initialisers, nested braces, strings inside arrays and implicit zero fill without us having to implement any of them, and it is the cross-check of the index against the C:

- `GlobalMatcher` pairs every variable with its symbol: a global by name; a file-static by file and name (a local symbol of that object); a static local as `function.name`, with a numeric suffix for a second of the same name (the suffix is a counter, so its order is declaration order). Any symbol that no variable accounts for **fails the build**. On Doom: 875 matched, 0 unaccounted for.
- Variables with no storage are listed, not errors: 62 unused `static const char rcsid[]` (the compiler drops them) and 11 declared `extern` and never defined (`scantokey`, `snd_*Device`, `skymap`, `hscalelight`/`vscalelight`/`dscalelight`, `ceilingfunc_t`, `statusbaractive`). None is used.
- A **relocation** is an address in the bytes: "the address of this symbol, plus that". `ImageBuilder` turns each into an address in emulated memory: a tier 3 variable's address plus the offset (`&table[2]`); a string literal interned in the data segment (one literal, one address); a function's index in the `FunctionTable` (1-based, sorted by name, 0 is NULL). A pointer at a tier 1 or 2 variable is an error: nothing can point at one by design, so it would mean the escape analysis is wrong. It has never happened on Doom, which is independent support for the analysis.

**Tier 3** (186 globals, 944 KB mostly zeros) is placed in the data segment, aligned as its section says, and emitted as `build/php/Image.php`: `Doom\A`, the address of each (`A::STATES`), and `Doom\Image::load($memory)`, which writes only the initialised chunks (base64 by address) because zeros are how memory starts.

**Tiers 1 and 2** (639 globals) are decoded from the same bytes, by type, into `build/php/Globals.php`: `Doom\G` with a key constant for each (`G::FINETANGENT = 'finetangent'`) and a top-level `$GLOBALS[G::X] = value;` for each. Pointers in them are addresses in emulated memory (`finecosine` is `A::FINESINE + 8192`). Types come from `ValueTypes`: the shape from `TypeResolver` (told which file spells it, since `anim_t` is two structs), the width from the symbol's size, and whether an integer is signed asked of clang unless it is a plain builtin (for an unnamed enum, by `__typeof__(variable)`, which a static local can't do and is an error).

- **Names** (`GlobalNames`): a global is its own name in capitals; a file-static is prefixed with its file (`AM_MAP_PLR`, `HU_STUFF_PLR`); a static local with its function, numbered if it repeats in one. Two the same in capitals are an error.
- **Platform files are left out** (`i_video`, `i_sound`, `i_net`, `i_system`: 50 tier 1/2 globals): they are hand-written, against X11 types we don't keep. A translated function that names one will fail to find its key, which is the signal to provide it.
- **Checked against what is known of Doom**: `finetangent` 4096 entries from -170910304 to 170910304, `tantoangle` ending at 536870912, `rndtable` 0, 8, ..., `mobjinfo[MT_PLAYER]` = {-1, S_PLAY, 100}, `weaponinfo[wp_pistol]` = {am_clip, S_PISTOLUP, S_PISTOLDOWN, S_PISTOL, S_PISTOL1, S_PISTOLFLASH}, `sprnames[0]` = "TROO".

## Build and startup budget (measured at step 18, in the container)

| stage | time | peak memory |
|---|---|---|
| `reduce` | 17 s | 151 MB |
| `index` | 0.8 s | 69 MB |
| `layout` | 1.1 s | 46 MB |
| `enums` | 2.0 s | 35 MB |
| `objects` | 3.3 s | 12 MB |
| `data` | 1.4 s | 38 MB |
| `emit` | 0.0 s | 4 MB |
| **`composer build`** | **about 26 s** | **151 MB (reduce)** |

(The AST files themselves are generated by the image build, once.)

- **`reduce` is the only stage over 130 MB**, because it decodes one translation unit's whole AST at a time. That is why `composer build` doesn't run on a small-memory host: use Docker, as everything here does.
- **`ConstantEvaluator` asks clang for only our constants** (`-ast-dump-filter=phpdoom_`) rather than decoding the whole AST of the probe, which for a probe that includes a C file is tens of megabytes of JSON for a few numbers. That took `layout` from 106 MB to 46 MB, `enums` from 112 to 35 and `data` from 166 to 38, and the build from about 35 s to about 26 s, with byte-identical output.
- **Startup of the emulated memory** (9.2 MB: 0.9 MB data, 256 KB stack, 8 MB heap of which the zone is 6): creating `Memory` is 8 ms and loading the image 2 ms, in about 68 MB of PHP memory (a PHP array is 16 bytes a word, so the memory is the bulk of it). Loading `Globals.php` is a few milliseconds more.
- **Still to measure once functions are translated**: frames per second, and the cost of the checked-versus-unchecked accessors. The numbers above are for the data side only.

## The reference build (`reference/`, `composer reference`)

Doom's original source compiled for i386 (the same clang, flags and ABI as the translation, plus `-O0 -fwrapv -fno-strict-aliasing`, because Doom relies on signed overflow wrapping), run **headless and deterministically**. It is the ground truth that the port is compared against. See `reference/README.md` for the file formats.

- **Only the platform layer is replaced** (`reference/i_video.c`, `i_sound.c`): no window, no sound, but `screens[0]`, the palette, lump lookups and sound handles behave as the original. `i_system.c`, `i_net.c` and the whole game are Doom's own, unchanged. The tracing is added by the linker (`--wrap=G_Ticker`, `--wrap=I_GetTime`), so no game code is edited.
- **The clock** returns one more every time it is asked, so the call sequence decides it and nothing else does. Game state depends only on the tic number (demo input is read per tic), so this changes only how tics fall between frames, and makes that repeatable too. The port's platform layer uses the same rule.
- **The trace** is one `T` line per tic (a 64-bit FNV-1a of the random-number indexes, every mobj on the thinker list, player 0, and every sector's floor, ceiling and light), one `F` line per finished frame (the indexed pixels and the gamma-corrected palette), and an `E` line at exit.
- **The shareware IWAD is built into the image** (`scripts/fetch-shareware.sh` from the Dockerfile, to `shareware/doom1.wad`): Doom v1.9's `doom1.wad`, from a fixed commit of Doom-Utils/shareware-collection, accepted only if its size, MD5 and SHA-1 (the published ones; v1.8's file is the same size with another MD5) and SHA-256 match, so the build fails otherwise. `Doom\Iwad::choose` makes `play.php` use `WAD=`, else a mounted `DOOM.WAD`, else that file, linking it as `doom1.wad` (shareware) or `doomu.wad`, the names the game identifies them by. The reference harness and `verify-port` still want the retail WAD (their demos 1-4 are its). Tests: `SharewareTest`, `IwadTest`.
- **The retail WAD** is mounted, never built into the image (`.dockerignore` excludes it, as `.gitignore` does): `docker run -v "$PWD/DOOM.WAD:/app/DOOM.WAD:ro" ...`. It is linked as `doomu.wad` so the game takes it as the Ultimate Doom it is. Checked against the published hashes of Ultimate Doom v1.9 (MD5 `c4fe9fd9...3`, SHA-1 `9b07b02a...3833`).
- **The demos are the four in the WAD** (`demo1`..`demo4`: E1M5, E2M2, E3M5, E4M2, skill 3). Their version byte is 109, the 1.9 format, and the source says 110, so `prep-doom.patch` changes `VERSION` to 109 (the only change to engine behaviour is that the shipped demos are accepted). The reference plays each to its end: 1,710, 2,347, 3,863 and 818 tics, which is exactly what each lump holds (4 bytes a tic).
- **The trace also has** an `R` line per `P_Random` call (value and calling function) and, for the tic named by `PHPDOOM_DETAIL_TIC`, a `D` line per state field. `compare-traces.php` (`includes/Trace/`) reports the first difference of each kind; the first wrong random call usually names the function at fault.
- **`composer reference:verify`** plays each demo twice and fails unless the traces are byte-identical, then compares with `reference/expected.txt` (hashes only, no WAD content), which `--update` rewrites. That is the regression guard: a change to the reference build that changes game behaviour shows up here.

## The translator (`includes/Translate/`, `composer translate`)

`translate.php` turns each function body in `build/index/functions/<file>/<name>.json` into a PHP function, written to `build/php/c/<file>.php` (namespace `Doom`, `strict_types`). `FunctionTranslator` follows the AST node for node; `Arithmetic` is the one place that knows how to keep a value in its C type; `IndexedEnvironment` answers "what is this name" from the earlier stages' output (`variables.json`, `globals.json`, `strings.json`, `enums.json`, `declarations.json`).

- **Clang has already done the thinking.** Promotions and the usual arithmetic conversions are explicit nodes (`ImplicitCastExpr`: `IntegralCast`, `LValueToRValue`, ...), and every node's `type` is the type its operation is done in. The translator never decides a type; it reads one. Anything it doesn't handle is a `TransformException` naming the function, the node kind and the line, never a guess.
- **Values.** An integer is a PHP int *in its own range*: signed types sign-extended, unsigned ones non-negative, so comparisons and `& | ^ >>` are PHP's own. A double is a float. A pointer is an unsigned 32-bit int (an address), `NULL` is 0. A comparison or logical result is carried as a PHP bool and becomes `(int)` only where used as a number, so `if (a < b)` is not `if ((int)(a < b))`.
- **Wrapping.** After `+ - * << ~ -` and conversions that can leave the type's range, the result is wrapped back (`($x << 32) >> 32` for signed 32-bit, `& 0xFFFFFFFF` for unsigned, and so on for 8 and 16). Signed overflow wraps, because the reference is compiled `-fwrapv`. Each expression carries bounds on its value, so `x & 255` is not wrapped first (the low bits are the same either way), `i + 1` where `i` is known small is not wrapped at all, and an operation on two constants is done at translation time.
- **Division and shifts.** `intdiv` and `%` truncate toward zero as C does. `INT_MIN / -1` is the one result out of range, and traps on the machine, so it isn't one a program has. Floating division is `fdiv`, because PHP's `/` throws on zero where C gives infinity. A shift count of the width or more is undefined in C and isn't handled.
- **64-bit.** `long long` is a PHP int, so addition, subtraction and multiplication that can overflow it go through `runtime/arithmetic.php` (`add64`, `sub64`, `mul64`, ...), because PHP turns an overflowing int into a float. A product of two values already known to be 32-bit (`(long long)a * b`, as in `FixedMul`) can't, and is plain `*`. The product of two *unsigned 32-bit* values can reach 2^64, so uses `mul32u`. An unsigned 64-bit type cannot be held at all and is an error (Doom has none).
- **Library calls** resolve to the namespace first: `abs(x)` in translated code is `Doom\abs` (`runtime/libc.php`), which wraps as the machine does (`abs(INT_MIN)` is `INT_MIN`, where PHP's is 2147483648). `I_Error` and the other platform functions are in `runtime/platform.php`. These runtime files are hand-written and autoloaded.
- **Statements.** `switch` is PHP's, with fall-through as in C; a C `continue` inside a `switch` inside a loop is `continue 2` (PHP counts a switch as a loop). A `for` with declarations declares before the loop, because a PHP `for` can't. A local with no initialiser is set to 0 so the PHP is defined where the C is undefined, and an inner block that reuses a name gets `$name_2`. `static` locals are skipped: they are globals, with their value from the compiled object.
- **Memory** (step 22). A place is an `Lvalue`: *plain* (a PHP variable, `$GLOBALS[G::X]`, a field `['name']` or element `[i]` of a tier 2 array) or *in memory*, which has an address expression. Reads and writes of memory use the `Access` forms (`$M[$a >> 2]`, with the byte and halfword shifts, and unsigned reads masked). A field is its address plus its offset, which is a number inlined from `layouts.json` through `Sizes`; an array element is the address plus `index * sizeof(element)`. A pointer is a PHP int: `p + n` scales by `sizeof(*p)`, `p - q` divides by it, and there is no wrapping because addresses stay inside the 9.6 MB image. `&` is only valid on a place in memory (the index decided which variables those are), `sizeof` is a constant from `Sizes`, a struct assignment between two places in memory is `memcopy`, and an assignment to memory used as a value is an inline expression for 32 bits and `store8`/`store16` (`runtime/memory.php`) for narrower. Accesses are aligned, as the compiler's are; a misaligned word access (which the original's x86 would have allowed) would read the wrong cell, and is not checked for.
- **The stack.** A local whose address is taken (tier 3) lives in a frame on the emulated stack: `$fp = Stack::$sp - FRAME; Stack::$sp = $fp;` on entry, and every `return` works out its value first and then gives the frame back. A parameter that has its address taken is copied into the frame on entry. A function that calls `alloca` (`__builtin_alloca` is mapped to the library's) gets a frame, however small, so that it is released on return. `Stack` is in `runtime/` (PSR-4 `Doom\`), as is `Machine`, which holds the memory, the heap (what `malloc` gives, via `BumpAllocator`) and the open files.
- **Hand-written functions win.** `translate.php` skips a function that already exists in `runtime/` (`function_exists("Doom\\name")`). This is how the platform layer is provided: `filelength` (a `struct stat` and `fstat`), `I_ZoneBase` and `I_Error`, and the two debug dumps that take a `FILE`. The libc functions (`runtime/libc.php`: string and memory functions, `malloc`/`realloc`, `alloca`, `open`/`read`/`lseek`/`close`, and a `printf` formatter over emulated memory) are hand-written the same way, and `exit` is PHP's own.
- **`goto`** is PHP's `goto`: a label is `name:` and a jump is `goto name;`. PHP has the same rule that a jump can't go *into* a loop or a `switch` (it refuses to compile it), and Doom's don't: they go forward and back within a body, out of loops, and into an `if` block (`stairstep` in `P_SlideMove`).
- **Function pointers** are indices into a table: the data stage numbers every function by sorted name (1 upward, 0 is NULL) and writes those into the initial data, and the translator uses the same numbering (`IndexedEnvironment::functionIndex`). `&f` and a function decaying to a pointer are the constant; `p == f` and `p == 0` are integer comparisons. A call through one is `ptrcall_<return>_<parameters>($index, ...)` (letters `v` void, `i` integer or pointer, `f` double), a helper that `translate.php` writes into `build/php/Functions.php` for each signature that is called, so the call and its result are typed. `Functions.php` also fills `Doom\Funcs::$table` with a closure of each function that exists (the rest throw `X is not translated yet`; index 0 throws for a call through NULL), so it is **loaded after the translated files**. `FunctionTableWriter` writes both for `translate.php` and for the tests.
- **Increments of memory used as a value** (`*p++`, `n->count--`, `m_head++`): the address is worked out once into a temporary, and the new value comes from the same inline store that an assignment used as a value uses; a postfix gives the old value by putting the opposite step back.
- **Structs as plain arrays.** A struct that nothing points at is a nested PHP array (fields by name, array elements by index). Copying one to or from a struct in memory is done field by field from the layout (`RecordShape`), between two plain ones PHP's value semantics copy it, and a local one starts as zeros. A local array is `array_fill`, or the initialiser's values followed by zeros; one in the frame with an initialiser is written as words when every value is a constant, and a value at a time when not. A local `enum` has its enumerators worked out in the function. `FILE` is an opaque pointer and `stdin`, `stdout` and `stderr` are `Doom\C_STDIN` and so on; `fopen`, `fprintf`, `fread`, `fwrite` and the others are in `runtime/libc.php` over PHP streams.
- **Not yet translated** (each is an error that says so): 57 of 715 functions. 36 are provided by hand in `runtime/`; the rest are the X11 and socket parts of the replaced `i_video`/`i_net`/`i_sound` files (not wanted: `runtime/headless/` provides those files' interface instead) and `Expand4`. A file calling a function that is neither translated nor provided is not written, and `composer translate` says what it waits for. Everything is written now (53 files), so the list is the platform layer's to-do: the real X11 `i_video`.
- **The headless platform layer** (`runtime/headless/`): `i_video`, `i_sound`, `i_net` are replaced whole (`REPLACED` in `translate.php`), written to do what the reference's do. `trace.php` writes the same trace as the reference harness by wrapping `G_Ticker`, `P_Random` and `M_Random` (translated as `__real_X`), and hashes the state and the framebuffer the same way. `composer play -- demo1 [trace]` plays a demo (`play.php`; mount `DOOM.WAD`), and `composer verify:port` plays all four and compares with the native reference. **Any warning or notice in the translated code is turned into an exception** by `play.php`, because it is a bug.
- **Seeing it: X11** (`runtime/X11.php`, through libX11 by FFI). `docker run --rm -e DISPLAY=<your X server> -v "$PWD/DOOM.WAD:/app/DOOM.WAD:ro" php-doom` (the image's default command is `play.php --display`; the translated game is built into the image) opens a window on that X server and plays Doom's own attract loop (title, demos, credits) in real time, at about 30 frames a second; `docs/PLAYING.md` has the setup for Windows, macOS and Linux. The game is an X client and the host's X server renders, so nothing is exposed on a port and nothing of ours runs on the host. A frame goes through the palette with one `strtr` over 256 four-byte pixels (a millisecond, and no per-pixel loop), is scaled by whole numbers (`SCALE`, default 2) by `strtr` for the width and repeated rows for the height, and is one `XPutImage` followed by `XSync` (so the game can't run ahead of a slow display). Only 24 or 32 bit true colour, least significant byte first, is supported. `Video::$screen` is where the headless video layer hands frames (`Screen`: `palette`, `frame`, `poll`); `poll` runs from `I_StartTic` and handles Expose (redraw) and the window manager's close message (`ScreenClosed`, which ends the game). Real time is `Clock::$realTime` (35 tics a second from `hrtime`) with a real `usleep`; the traced runs keep the counter clock, so they are unchanged. **Keys** (`runtime/Keys.php`, `X11`): the window selects key and focus events; each key is turned into Doom's code by `Keys::fromKeysym` (the original's `xlatekey`, unmapped keys passing through as it did) and handed to the callback given with `onKey`, which `play.php` points at `Video::postKey`, which writes an `event_t` into emulated memory and calls the translated `D_PostEvent`. The keys that are down are let go of when the window loses the keyboard (the original left them down), and detectable auto-repeat is asked for (a held key is one press, not a release and press per repeat). The mouse isn't supported. **Scripted input** (`PHPDOOM_INPUT=<file>`, lines of `call down|up key`, in `Video::scripted` and `reference/i_video.c` alike, with `PHPDOOM_STOP_TIC` to end a run that isn't a demo) types keys at the same call of `I_StartTic` into the reference and the port, so that input is verified as demos are: `tests/Fixtures/input/*.input` is run by `composer verify:port` and the traces compared. The first scenario opens the menu, starts a game, walks, turns, runs, fires and uses (901 tics, identical). `X11Test` runs against a real X server (Xvfb, in the image for that and nothing else) and reads the window's pixels back. Two things bit while writing it: libX11 must not be `dlclose`d and loaded again in one process (so the FFI handle is kept), and a connection must be closed while its server is still there (`X11::close()`).
- **malloc has slack.** Doom's `IdentifyVersion` allocates one byte too few for `"%s/doomu.wad"` and glibc hides it; `malloc` here pads each block by 8 bytes so the same overrun is harmless (`LibcTest`). Without it the game failed to find its WAD depending on the length of the directory name.
- **Accesses that aren't aligned.** `*(int *) charptr` is legal on x86 at any address; emulated memory is words. Where the C *casts a char pointer to a wider one*, the translator emits `ua_read32s` and friends (`runtime/memory.php`), which work at any alignment; everywhere else it emits the inline forms, which assume alignment. (Doom does it to compare sprite names four characters at a time.) `PHPDOOM_CHECK_ALIGN=1 composer translate` instead makes every other 16/32-bit access assert alignment, to find a place where C doesn't say so but the data is unaligned.
- **Runtime shadowing.** Namespace `Doom` has C's `fopen`, `sprintf`, `fseek` and so on, and PHP resolves an unqualified call to them before PHP's own, so inside `runtime/` a call meant for PHP's is written `\fopen(`. `RuntimeShadowingTest` fails if one isn't.
- **A file is written only if everything in it translated and everything it calls exists** (translated in another written file, or in `runtime/`). So `build/php/c/` is always internally complete and `composer analyse:built` stays clean.

### How it is tested

- **Against the compiler** (`tests/Unit/Translate/SemanticsTest.php`, `Differential.php`). `tests/Fixtures/semantics/semantics.c` has about 160 small functions over arithmetic, conversions, narrow and 64-bit types, comparisons, compound assignment, increments, switch, loops, tier 1 and 2 globals, calls and doubles. Each is compiled for i386 (the reference's flags) and run natively, and translated and run in PHP, over every combination of awkward values for its parameter types (zero, one, minus one, the edges of the type, powers of two around them), and the printed results are compared as text. I broke the translator three ways on purpose and the suite failed each time.
- **Against Doom itself** (`DoomFixedTest.php`): `FixedMul` and `FixedDiv` from the real `m_fixed.c` AST against the original compiled, over about 300,000 inputs including the hardest for the double division (`a * 65536 = m * b +- 1`). And as an end-to-end check, the translated `P_Random` reproduces all 12,180 calls in the reference's trace of demo 1.
- **Memory and pointers against the compiler** (`MemorySemanticsTest.php`, `tests/Fixtures/semantics/memory.c`): about 30 functions over fields of every width and sign, arrays of structs, pointer walking and arithmetic with element sizes of 1, 2, 4 and 12, address-taken locals and parameters (the frame, early returns, nested frames), `sizeof`, struct copy, string literals, and assignments to memory used as values. The test environment treats globals, locals and parameters named `m_*` as in memory (the real pipeline decides by escape analysis), and the fixture's struct layouts are checked against the compiler by `_Static_assert`.
- **A real WAD** (`WadTest.php`, `composer verify:wad`; skipped without `DOOM.WAD` and a built `build/php`): `tests/Fixtures/wad/wadreport.c` links Doom's own `w_wad.c` and `z_zone.c` (with `I_Error` and `I_ZoneBase` replaced) natively and prints the lump directory, a hash of every lump read through the zone (with some kept `PU_STATIC` so the zone fragments), and `Z_FreeMemory()` as it fills and purges. `wadreport.php` does the same through the translated functions over emulated memory, and the two outputs are compared line by line (2,679 lines for the Ultimate Doom WAD). Breaking the block-splitting rule in the translated `Z_Malloc` changes 72 of them.
- **Control flow and pointers** (in `semantics.c` and `memory.c`): `goto` forwards, backwards, out of loops and a `switch`, and into a block; function pointers held in locals, globals, a table and a struct field in memory, passed as arguments, compared and called both ways; increments used as values on memory of every width; local arrays (zero-filled, initialised, two-dimensional, from strings); local enums; and structs copied between plain arrays and memory in both directions.
- **PHPStan on the generated code** (`composer analyse:built`), with `GlobalsTypeExtension` telling it what is in each `$GLOBALS[G::X]` (otherwise everything touching a global is `mixed` and the analysis finds nothing). A translator bug that produces wrong types shows up there.

### The x87 caveat, and why it doesn't matter here

On i386 the compiler evaluates `double` arithmetic in the x87's 80-bit registers (`FLT_EVAL_METHOD` 2) where PHP uses 64-bit doubles, so an expression with *two* floating operations in it can round differently (`a * b + 1` did, in the semantics suite, which is why its fixture stores the intermediate). Doom's only live floating point is `FixedDiv2` (`a / b * 65536`); the rest (`R_InitTables`, `R_InitPointToAngle`) is `#if 0`. There it is harmless, and provably: the quotient is within 1/|b| of a whole number or exactly one, and the value is below 2^47/|b|, so it is at least 2^-47 away in relative terms, far more than the 2^-53 a double rounds by. So truncating a double and truncating an 80-bit value give the same integer for every input `FixedDiv` can pass it. `DoomFixedTest` checks it empirically on the hardest inputs. If floating point is ever added anywhere else, this needs thinking about again.

## Static analysis

PHPStan (level `max`) runs over everything: the tests, our build code, and the PHP that the build generates. Everything is run through Docker.

| Command | Runs | Needs |
|---|---|---|
| `composer test` | PHPUnit | |
| `composer analyse` | PHPStan on `includes/`, `tests/` and the stage scripts (`phpstan.neon`) | |
| `composer analyse:built` | PHPStan on the generated `build/php/` (`phpstan.built.neon`) | `composer build`, which writes `build/php/Structs.php`, `Enums.php`, `Image.php` and `Globals.php` so far |
| `composer check` | `test` + `analyse` | |
| `composer objects` | compiles the 62 files to i386 objects and cross-checks every data symbol against the index | `composer index` |
| `composer data` | places tier 3 globals in the memory image and decodes the initial values of tier 1 and 2 into `build/php/Image.php` and `Globals.php` | `composer layout`, `objects` |
| `composer reference` | builds the headless reference game to `build/reference/doom-ref` | the submodule, patched |
| `composer reference:verify` | plays all four demos twice, checks they are identical and match `reference/expected.txt` | the WAD, mounted |
| `composer play -- <demo> [trace]` | plays a demo through the translated game, headless, writing a trace | `composer build`, `DOOM.WAD` |
| `composer verify:port` | plays all four demos through the reference and the port and compares the traces | `composer build`, `DOOM.WAD`, the reference |
| `composer verify:wad` | the translated `w_wad` and `z_zone` against the original on a real WAD (needs `DOOM.WAD` and a build; mount the WAD in Docker) | `composer build` |
| `composer translate` | translates the function bodies to `build/php/c/` and lists what isn't translated yet | `build` through `data` |
| `composer enums` | evaluates every enumerator with clang into `build/index/enums.json` | `composer reduce` |
| `composer build` | `reduce`, `index`, `layout`, `enums`, `objects`, `data` and `emit` in turn (the translation stages will be added here) | the AST files (the image build generates them) |

For example: `docker run --rm php-doom composer check`. The image contains the source as it was when it was built, so rebuild it (or bind-mount the changed files) to analyse local edits.

Rules:

- These are separate commands rather than a PHPUnit test: static analysis is slow, caches its results, and the built PHP only exists after a build. A type error and a failing test are different kinds of failure.
- **Our code** is held to `max` with no baseline: nothing is excused. (There used to be one, for the old JSONPath-based code, which has been deleted.)
- **Built PHP has no baseline.** Generated code must be clean, so an error there is a bug in the translator. PHPStan reports invalid types, unknown classes, wrong return types and undefined constants, and a syntax error stops the analysis, so that gets caught as well.
- **Emit `const NAME = value;`, not `define()`.** PHPStan cannot see constants created by `define()`, so any generated code using them gets `Constant X not found` and `mixed` types.

## Toolchain

- clang 18 (`CLANG_VERSION` in the Dockerfile). The JSON AST format changes between clang releases, so bump it deliberately.
- PHP 8.5 (`PHP_VERSION` in the Dockerfile). The only Composer dependencies are for development (PHPUnit and PHPStan), so there is nothing to ignore a platform requirement for.
