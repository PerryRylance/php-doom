# Plan

## Goals
The aim of this project is not just to provide a built version of DOOM running on PHP, it's to provide a working "translation" so that anyone can download the repo - no distributed release - install the linuxdoom submodule, and then run the transformation (and game) on their own machine.

Constraints that follow from this:
- The translation must be reproducible: pinned clang version, pinned submodule, one documented target ABI.
- The translation must be reasonably quick and lean. No step should make the DX "like walking through treacle".
- The user supplies their own WAD. We never distribute one.

## Phase 0: Housekeeping
1. ~~Commit or stash the current WIP so we start from a clean tree.~~
2. ~~Untrack `.phpunit.result.cache` and add it to `.gitignore`.~~
3. ~~Fix the enum translation (explicit initialisers must update the running value: `enum { A = 5, B }` gives B = 6). Write the failing test first.~~
4. ~~Fix the Dockerfile (`apt install -y`, the broken `base=$(...)` loop, submodule handling) and pin the clang version, because the JSON AST format changes between releases. `scripts/generate-asts.sh` is the working copy to crib from.~~

## Phase 1: Decisions that everything else depends on
5. ~~Settle the target ABI. Proposal: i386 (`-m32`), 4-byte pointers, used for the AST dump, the memory layout and the reference build alike. If these disagree nothing lines up.~~
6. ~~Settle which variables live in emulated memory. Proposal: anything address-taken, any array and any struct lives in memory; unaddressed scalars are plain PHP variables.~~ Decided and measured, see `docs/CONVENTIONS.md`.

6b. ~~Install PHPStan and have it run as either part of the test or on a separate command?~~ Done: separate commands, run through Docker, over the tests, our build code, and the built PHP. See "Static analysis" in `docs/CONVENTIONS.md`. The baseline (`phpstan-baseline.neon`) freezes the 113 errors in the legacy JSONPath-based code, which steps 7 to 10 delete; it should shrink to nothing as they land.

## Phase 2: Optimise the source we're working from
7. ~~Replace the JSONPath walk with a reduce stage followed by an index stage. The design comes from measuring the i386 ASTs: the raw dumps are 579 MB pretty-printed (about 240 MB compact), but Doom's own declarations deduped across translation units are about 49 MB compact. Of that, function bodies are 30 MB (715 functions, median 23 KB, largest 590 KB), global data initialisers are 16.6 MB (235 variables; `states` alone is 5.6 MB), and everything else is about 2 MB.~~ Done: `composer reduce` then `composer index`.
   - **No streaming parser.** Decoding the largest whole raw TU (`info.ast.json`, 30 MB) peaks at 152 MB with plain `json_decode`, which is comfortable when TUs are handled one at a time and reduced immediately. `pcrov/jsonreader` has been removed from `composer.json`.
   - **Reduce stage:** read each raw AST once, one TU at a time, and write three kinds of small artefact:
     - `declarations.json`: Doom's types, typedefs, enums, prototypes and global declarations without initialisers, merged and deduped across TUs (about 2 MB)
     - one file per function body, keyed by C file and function name so that statics don't collide
     - one file per global initialiser (this may become unnecessary for tier 3 data if step 17 harvests the initial memory image from the compiled object files)
   - dedupe by `(file, offset, kind, name)`, which fixes the duplicate typedefs/structs. Not by clang's `id`: ids are heap addresses and differ in every translation unit (`fixed_t` has three different ids in three TUs but is always at `m_fixed.h` offset 924), so references to a declaration (`referencedDecl.id`, `ownedTagDecl.id`, `typeAliasDeclId`) have to be remapped to the stable identity
   - track `loc.file` statefully while reading, because clang omits it when unchanged, which fixes the deprecation warnings. Splitting nodes out of their context destroys that convention, so every kept node must be written with its file and line explicit
   - drop system headers and clang's implicit built-ins (see the decision below on what happens to references to them)
   - **Index stage:** works from the small artefacts, loading bodies and initialisers one at a time. It records, for every variable, which tier it belongs to under the rules in `docs/CONVENTIONS.md` ("Where variables live"). That needs a whole-program escape analysis: a variable escapes if its address is taken (`&x`, `&a[i]`) or an array decays to a pointer anywhere, in any translation unit. The analysis must be conservative: anything it doesn't recognise as plain indexing or member access counts as escaping. Prototype: `docs/prototypes/escape-analysis.php`
   - **Status:** both stages are built and tested (`includes/Reduce/`, `includes/Index/`; formats and guarantees in `docs/CONVENTIONS.md`, "Reduced AST" and "Variable index"). The reduce stage produces 2,712 declarations, 715 function bodies and 235 initialisers (49 MB), peak 162 MB, deterministic. The index stage classifies 3,310 variables (2,869 tier 1, 174 tier 2, 267 tier 3) in 75 MB, with the reason for every escape. Building them found clang quirks that would otherwise have silently corrupted data: the `array_filler` children, implicit built-ins sharing a location with the real declaration, declarations a macro generates sharing both locations, and names pasted in clang's scratch buffer. The index counts agree with the prototype's (e.g. local structs 2 pure / 27 escaping against 2 / 31, the difference being same-named locals the prototype merged).
   - **Decision:** the referenced closure of system declarations is deferred. Bodies refer to system declarations by an identity that isn't kept, but the reference carries kind, name and type inline, which is all the work so far needs. Revisit if a consumer needs more, for instance a system struct's layout.
8. ~~Get struct layout (sizes and offsets) from clang for the i386 target, rather than computing alignment ourselves. Findings so far (clang 18):~~ Done: `composer layout` (`includes/Layout/`; see `docs/CONVENTIONS.md`, "Struct layouts").
   - the JSON AST contains no layout data at all
   - `-Xclang -fdump-record-layouts` prints to stdout (so it can't share a run with the AST dump), has no field names, and is lazy: it only lays out records the translation unit needed, so some structs silently never appear, even with `-complete`
   - so instead, generate a probe C file from the declaration index in step 7 with one constant per struct and field, e.g. `enum { SIZE_foo_t = sizeof(foo_t) }; enum { OFF_foo_t_bar = __builtin_offsetof(foo_t, bar) };`. Clang evaluates these into `ConstantExpr` values in the JSON AST, which is the same shape the enum translator already reads
   - the result is named, covers exactly the structs we ask for, and a bad field name is a compile error rather than a silent gap
   - bitfields can't be probed with `offsetof`; handle them separately if Doom turns out to have any
   - **Status:** 86 layouts from 12 probe files, checked against known WAD and `state_t` sizes. Not covered: the two records declared inside functions (listed by the command; `InitExpand2` is platform code, and `W_CheckNumForName`'s union is trivial). Bit-fields are an error (there are none).
9. ~~Memory budget is a gate on steps 7 and 8.~~ Dropped: the hard limit was useful for getting the AST down to a sensible size, but it isn't a constraint any more. The stages run with PHP's own default (unlimited for the CLI). Memory is still worth watching as we go, and we can set a limit again later if it matters.
10. ~~With JSONPath gone, delete the path cache, `assertKind` and the `QueriesJsonDocument` trait rather than fixing them. Replace with proper assertions that report the failing node in the error. Whatever remains cached must be keyed on the AST contents or mtime so regeneration invalidates it. Also remove the `remorhaz/*` packages, and with them the two things that exist only because of those packages: `php-intl` in the Dockerfile (they require `ext-intl`) and `--ignore-platform-req=php` on the composer install (they only declare support up to PHP 8.3).~~ Done, by deleting the whole old pipeline: the JSONPath scanners, translators and contexts, the path cache, `assertKind`, the `QueriesJsonDocument` trait, `build.php`, `doom.php`, their tests and fixtures, and the PHPStan baseline. The enum and struct translators will be rewritten against the index (steps 15 and 16), and the old ones stay in git history. `remorhaz/*`, `ghostwriter/case-converter`, `nikic/php-parser` and `marcj/topsort` are no longer dependencies (add the last two back when something uses them), as are `php-intl` and `--ignore-platform-req=php`. `composer build` now runs reduce, index and layout.

## Phase 3: Memory model and struct codec
11. ~~Benchmark the candidate memory representations on the real hot operations (byte write, 32-bit read/write, a column-drawer-shaped loop, struct read/write), under JIT and non-JIT:~~ Done: `benchmarks/memory/`, results and recommendation in `docs/CONVENTIONS.md` ("Memory representation (tier 3)"). Recommendation: a packed array of signed 32-bit words, reached through a function-local `global $M;`.
    - a PHP string with `ord` / `unpack` / `pack`
    - a packed array of 32-bit ints
    - `SplFixedArray`
    - an FFI buffer
12. ~~Settle the memory model from the results and write unit tests for it. Scope: a flat buffer, a globals and string-literal segment, and a trivial bump allocator for the few direct `malloc` calls. Doom's own `z_zone.c` is transpiled and runs on top of this, so we do not write a second zone allocator.~~ Done: `includes/Memory/`, see `docs/CONVENTIONS.md` ("The memory model"). The stack is a region in the layout only: the frame handling is inline code, so it comes with the emitter.
13. ~~Build the struct codec: a generated, layout-driven way to "cast" a struct over the memory using `pack` / `unpack` (format strings generated from the clang layouts), covering everything DOOM does: nested structs, arrays, pointers as ints, unions, `sizeof`, `offsetof`, and the casts and overlays used for WAD data and the zone. Whether this is `Serializable`, `__serialize`/`__unserialize` or plain methods is an implementation detail to settle here.~~
14. ~~Benchmark the codec in hot-path shapes (per-tic thinker updates, BSP and segment traversal). If hydrating an object per access is too slow, also emit offset constants and inline accessors for hot code, and keep the codec for bulk, cold and test use. Decide by measurement.~~ Measured: inline offsets 26 ns/mobj/tic vs codec 16,400 ns (JIT). Emit offsets and inline accessors for all translated code; the codec is for cold, bulk and test use only.

## Phase 4: Back to the translation
15. ~~Emit all structs in the shape settled in steps 13 and 14, using the clang layouts.~~ Done: `composer emit` writes `build/php/Structs.php`, a class of offset, size and array-stride constants per struct (`includes/Emit/`); see `docs/CONVENTIONS.md`. Also fixed `anim_t` (a private typedef in two files) being silently confused in the layouts.
16. ~~Emit enums and typedefs from the declaration index. Emit `const NAME = value;` declarations rather than `define()` calls: PHPStan cannot see `define()`d constants (code that uses them gets `Constant X not found` and `mixed` types), and `const` is also what opcache can inline.~~ Done: `composer enums` (clang evaluates every enumerator, since the AST has values for only 51 of 1,689) and `composer emit` writes `build/php/Enums.php`. `true` and `false` can't be PHP constants, so they are inlined by the translator. Typedefs emit nothing: the translator uses clang's types; see `docs/CONVENTIONS.md`.
17. ~~Emit globals, following the rules in `docs/CONVENTIONS.md`.~~ Done, **by a revised approach:** rather than evaluating C initialisers ourselves from the AST (designated initialisers, nested braces, string-in-array, implicit zero fill, `&states[S_X]`), compile Doom's own i386 objects (`clang -c -fdata-sections`) and read the initial bytes and relocations straight out of the ELF files, so the compiler's own answer is the data. That replaces the `nm` cross-check with something stronger: every data symbol has to pair with a variable in the index, or the build fails. Sub-steps:
    - ~~17a. Compile the objects and read them: `ObjectCompiler`, `ElfObject` (sections, symbols, REL relocations with their implicit addends), `composer objects`.~~ Done.
    - ~~17b. Pair every variable (global, file-static, static-local with its `.N` suffix) with its symbol: `GlobalMatcher`. On Doom: 875 matched, 73 with no storage (62 unused `rcsid`; 11 declared `extern` and never defined, none used), 0 unaccounted-for symbols.~~ Done.
    - ~~17c. Tier 3 as an initial memory image: place each tier 3 variable in the data segment (alignment from its section), intern string literals (relocations into `.rodata.str*`), turn relocations into addresses (`&states[S_X]`, `&table[2]`) and function addresses into function-table indexes, emit the image and a class of address constants.~~ Done: `ImageBuilder`, `Image.php` (186 globals, 944 KB, 109 functions pointed at).
    - ~~17d. Tiers 1 and 2: a generated class of key constants (`G::DC_X = 'dc_x'`, file prefix for statics) and top-level `$GLOBALS` initial values, decoded from the patched bytes using the layouts and the codec, with signedness asked of clang. Pointers in them are the same emulated addresses.~~ Done: `ValueTypes`, `GlobalNames`, `GlobalsEmitter`, `Globals.php` (639 globals; the 50 in the hand-written platform files are left out).
18. ~~Observe where we are on memory and time now that the rewrite is complete, and fix regressions.~~ Done for the data side (functions don't exist yet, so there is no frame time to observe): `composer build` is about 26 s and peaks at 151 MB in `reduce` only; startup of the 9.2 MB memory is about 10 ms. The regression found and fixed was probes decoding whole ASTs (`layout`, `enums` and `data` peaked at 106, 112 and 166 MB, now 46, 35 and 38). See `docs/CONVENTIONS.md` ("Build and startup budget"). Frame time is for step 23 onwards.

## Phase 5: Verification before building
19. ~~Build the reference: the original source compiled natively with the same ABI (`-m32`), headless, deterministic.~~ Done: `reference/`, `scripts/build-reference.sh`, `run-reference.sh`, `verify-reference.sh`. All four built-in demos play to their end, twice-identical, with per-tic state hashes and per-frame framebuffer hashes. `prep-doom.patch` now also sets `VERSION` to 109 so the shipped demos are accepted. See `docs/CONVENTIONS.md`.
20. Differential harness: play a demo (`.lmp`) through both the reference and the port, dump a hash of game state and framebuffer per tic, and diff. This is what catches int32/uint32 wraparound bugs, so it exists before the first translated function does.

## Phase 6: Vertical slice, then widen
Once we're past the above we can start building, vertically rather than layer by layer, running something at each step:
21. `m_fixed`, `tables`, `m_random`, with typed-expression emission that inserts int32/uint32 wrapping from clang's types and implicit casts.
22. `w_wad` and `z_zone`, reading a real WAD.
23. The renderer (`r_*`), pointing at the harness.
24. Game logic (`p_*`, `g_*`, `d_*`, and so on).
25. Hand-written platform layer: `i_video` (FFI to libX11, XPutImage first, XShm only if needed), `i_system`, `i_sound` (stub), `i_net` (stub). Single player only.

## Out of scope
Sound, networking, multiplayer.
