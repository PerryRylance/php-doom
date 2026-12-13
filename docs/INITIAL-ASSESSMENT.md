What's there

About 400 lines of PHP take clang's -ast-dump=json output, find enums and structs with JSONPath, and print define() calls and empty property-only classes. It's tidy: tested, with fixtures, a path cache and error messages that name the file and path. Coverage is about 2% of the problem. There are no functions, expressions, globals or pointers yet.

a. Is it a good start?

The tooling is good. The architecture isn't built for the hard part.

Going to an AST was the right call, and better than you may realise. Clang has already expanded the macros, resolved the types and inserted every implicit cast. That matters for int32 and uint32 wraparound, because PHP has 64-bit ints and angle_t arithmetic needs wrapping to match C.

Problems I found:

- The struct output is the wrong shape. Translators/Struct.php makes a typed-property class per struct, with setType($property->type->qualType). For pointers, arrays and function pointers that produces invalid PHP types like struct foo *.
  - Doom constantly overlays structs on raw bytes, e.g. (column_t*)((byte*)patch + LONG(patch->columnofs[x])) and (mapvertex_t*)lumpdata.
  - It also casts thinker_t* to mobj_t* and (byte*)ptr - sizeof(memblock_t) in the zone allocator.
  - A PHP class can't be cast onto bytes. You have to pick a memory model before writing struct emission, and you haven't yet.
- It doesn't scale. build/ast is 558 MB, because every translation unit re-dumps every header (about 10 MB each). The build OOMs at 128 MB. queryWhereId runs a JSONPath scan over the whole document per struct field, which is O(n²). pcrov/jsonreader is in composer.json but unused.
- Clang omits loc.file when it is unchanged from the previous node. isTranslatable assumes it's always there. That is what the null deprecation warnings in the tests are telling you. Filtering by file needs a stateful walk.
- Duplicate typedefs. Contexts/Struct.php throws "Duplicate identifier" before checking whether the struct is translatable. A header typedef shows up in every TU, so I'd expect it to fire as soon as the build gets past the OOM.
- Enum values are wrong after an explicit initialiser. Translators/Enum.php uses its own $index++. In enum { A = 5, B }, B comes out as 1. C gives 6. It's latent in the data so far.
- assertKind can't report its own failure. It interpolates a SelectResultInterface (not stringable) into the message, so it fatals instead of throwing.
- The path cache keys on file existence only. It goes stale when an AST is regenerated, which is probably why there were two caching-fix commits.
- The Dockerfile loop is broken. base=$(...) \ clang ... "${base}..." expands $base before the assignment. scripts/generate-asts.sh is the working copy.

b. Salvageable or start again?

Keep the decisions and discard most of the code. The ~400 lines are cheap to throw away.

Keep:
- the clang invocation
- prep-doom.patch
- the submodule setup
- the fixture-based test approach
- the pinpoint-on-failure error reporting

Replace the JSONPath-plus-string-emitting-translator core. It can't carry expression and statement translation. You want one streaming pass that builds a compact internal tree of your own node classes, deduplicated by clang node id. Then emit with nikic/php-parser, which is already a dependency, but for function bodies rather than just class stubs.

c. Paths

Your performance bet is better than it looks. Doom does about 64k pixels a frame at 35 fps. Even with overdraw, that's roughly 10M byte writes a second. PHP 8.5 with the JIT can do that. The real risks are memory model and integer semantics, not speed.

Good paths
1. Flat memory model. One PHP string or buffer holds the "C heap". Pointers are ints and struct fields are fixed offsets. That makes overlays, the zone allocator, sizeof, ptr - base and the (int*)&var casts in the defaults table behave as in C.
2. Spike before generating anything. Hand-write R_DrawColumn, R_DrawSpan, Z_Malloc and a lump read in PHP on that model, and benchmark with JIT. This tests your thesis in a day. Then make the generator emit what you validated.
3. Hand-write the platform layer (i_video, i_system, i_sound, i_net) and transpile the rest, which is about 40k lines of pure logic. For X11, use FFI to libX11 (FFI is loaded here). Use XPutImage first and XShm only if you need it.
4. Differential testing against the native build. Doom demos are deterministic. Dump a hash of game state or the framebuffer per tic from the clang-built original and from the port, and diff. That is how you find int-wrap bugs. Build the reference with -m32, since the source assumes 32-bit pointers, as your own patch to m_misc.c shows.
5. Single player, no sound, no network. You've already disabled SNDSERV.

Paths to avoid
- Struct classes with typed properties for anything that gets cast or overlaid.
- A pointer object per pointer, whether ArrayAccess or a reference wrapper. Every dest++ allocates, and the column drawer would crawl.
- Going layer by layer through every construct before anything runs. You'd have no feedback until the end. Go vertically instead: m_fixed, tables, m_random, w_wad, z_zone, then the renderer.
- Using FFI structs for the game data to avoid the memory model. It's tempting, but per-access overhead is high in hot loops. Use FFI for X11 only.

Overall: the project is viable, and I'd keep going, but with the architecture changed first. I can build the spike (flat-memory drawers and zone allocator with a benchmark) as a first step. It tells you quickly whether the rest is worth writing.
