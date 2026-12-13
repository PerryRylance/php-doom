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

## Toolchain

- clang 18 (`CLANG_VERSION` in the Dockerfile). The JSON AST format changes between clang releases, so bump it deliberately.
- PHP 8.5 (`PHP_VERSION` in the Dockerfile). The JSONPath libraries only declare support up to 8.3, so Composer installs with `--ignore-platform-req=php` until they are removed.
