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

`composer reduce` turns the raw clang ASTs (`build/ast/`, about 580 MB) into the small artefacts everything else works from. It reads one translation unit at a time (peak about 162 MB, inside the 256 MB budget it runs under) and its output is byte-for-byte identical from run to run.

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

## Struct layouts (`build/index/layouts.json`)

`composer layout` asks clang for the size, alignment and every field's offset and size, for every struct and union in the declaration index (86 of them: 87 records less forward declarations, plus nested ones). Nothing about layout is computed by us, and nothing is guessed: on i386 a `double` or `long long` inside a struct is 4-byte aligned, which a hand-written alignment rule would get wrong for anyone used to x86-64.

How: `ProbeGenerator` writes C files of `enum { phpdoom_3_size = sizeof(foo_t) }; enum { phpdoom_3_0_offset = __builtin_offsetof(foo_t, bar) };`, clang compiles them with `-ast-dump=json`, and `Layouter` reads the evaluated `ConstantExpr` values back. A field that doesn't exist is a compile error, not a missing number.

- One entry per record: `id` (the record's stable identity), `type` (how C names it), `kind`, `size`, `align`, and `fields` with `name`, `offset`, `size`. Nested records have their own entries.
- `type` is the C spelling used to ask: `struct tag` for a tagged record, the typedef's name for an anonymous one, and `__typeof__(((outer *) 0)->field)` for an unnamed record nested in another. Something that can be named no way at all is an error.
- A record defined in a header is probed from one file that includes all of them. One defined in a `.c` file is only visible inside that file, so its probe includes the `.c` file and asks at the end.
- Bit-fields are an error, because `offsetof` can't measure them. Doom has none.
- The probes use the same flags as the ASTs (`scripts/clang-flags.sh`), so the two can't disagree about the target or the defines.
- **Not covered: records declared inside a function**, which can't be named from outside. There are two: `InitExpand2` (`i_video.c`, platform code we hand-write) and `W_CheckNumForName` (`w_wad.c`, a 9-byte/two-int union used to compare lump names). The command lists them. The second is simple enough to translate directly when `w_wad` is done.

Checked against sizes known independently of clang (`docs/prototypes/layout-validation.php`): all the WAD lump structs (`mapvertex_t` 4, `maplinedef_t` 14, `mapsector_t` 26, `mapthing_t` 10, ...), `state_t` 28, `lumpinfo_t` 20, `ticcmd_t` 8.

## Static analysis

PHPStan (level `max`) runs over everything: the tests, our build code, and the PHP that the build generates. Everything is run through Docker.

| Command | Runs | Needs |
|---|---|---|
| `composer test` | PHPUnit | |
| `composer analyse` | PHPStan on `includes/`, `tests/`, `build.php`, `doom.php` (`phpstan.neon`) | |
| `composer analyse:built` | PHPStan on the generated `build/php/` (`phpstan.built.neon`) | a previous `composer build` |
| `composer check` | `test` + `analyse` | |
| `composer check:all` | `check` + `build` + `analyse:built` | the AST files (the image build generates them) |

For example: `docker run --rm php-doom composer check:all`. The image contains the source as it was when it was built, so rebuild it (or bind-mount the changed files) to analyse local edits.

Rules:

- These are separate commands rather than a PHPUnit test: static analysis is slow, caches its results, and the built PHP only exists after a build. A type error and a failing test are different kinds of failure.
- **Our code** is held to `max`, with a baseline (`phpstan-baseline.neon`) that freezes the errors in the legacy JSONPath-based code. The baseline may only shrink: new code must be clean, and removing legacy code removes its entries. Regenerate it (rarely, and only to remove entries) by bind-mounting the file so the result lands in the repo, e.g. `docker run --rm -v "$PWD/phpstan-baseline.neon:/app/phpstan-baseline.neon" php-doom composer analyse -- --generate-baseline phpstan-baseline.neon`.
- **Built PHP has no baseline.** Generated code must be clean, so an error there is a bug in the translator. PHPStan reports invalid types, unknown classes, wrong return types and undefined constants, and a syntax error stops the analysis, so that gets caught as well.
- **Emit `const NAME = value;`, not `define()`.** PHPStan cannot see constants created by `define()`, so any generated code using them gets `Constant X not found` and `mixed` types.

## Toolchain

- clang 18 (`CLANG_VERSION` in the Dockerfile). The JSON AST format changes between clang releases, so bump it deliberately.
- PHP 8.5 (`PHP_VERSION` in the Dockerfile). The JSONPath libraries only declare support up to 8.3, so Composer installs with `--ignore-platform-req=php` until they are removed.
