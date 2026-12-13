#!/usr/bin/env bash
#
# Builds the reference: Doom's own source for i386, with the platform layer replaced by reference/ and the tracing
# added by the linker (see reference/README.md). Output: build/reference/doom-ref
#
# CLANG  clang binary (default: clang)
#
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$ROOT"

CLANG="${CLANG:-clang}"
SRC="external/doom/linuxdoom-1.10"
OUT="build/reference"

mkdir -p "$OUT/obj"

export CLANG
mapfile -t FLAGS < <("$ROOT/scripts/clang-flags.sh")

# NB: -fwrapv because Doom's fixed-point arithmetic relies on signed overflow wrapping, and -O0 -fno-strict-aliasing
# because it also relies on its casts doing what they look like. The translation is held to the same meaning
CFLAGS=("${FLAGS[@]}" -w -O0 -g -fwrapv -fno-strict-aliasing -fno-common -fno-pie -I"$SRC" -Ireference)

objects=()

for file in "$SRC"/*.c; do
    base="$(basename "$file" .c)"

    # NB: Replaced by reference/
    case "$base" in i_video | i_sound) continue ;; esac

    "$CLANG" "${CFLAGS[@]}" -c "$file" -o "$OUT/obj/$base.o"
    objects+=("$OUT/obj/$base.o")
done

for file in reference/i_video.c reference/i_sound.c reference/harness.c; do
    base="$(basename "$file" .c)"

    "$CLANG" "${CFLAGS[@]}" -c "$file" -o "$OUT/obj/ref_$base.o"
    objects+=("$OUT/obj/ref_$base.o")
done

"$CLANG" --target=i386-linux-gnu -m32 -fuse-ld=bfd \
    -no-pie -rdynamic -Wl,--wrap=G_Ticker -Wl,--wrap=I_GetTime -Wl,--wrap=P_Random -Wl,--wrap=M_Random \
    "${objects[@]}" -lm -ldl -o "$OUT/doom-ref"

echo "Built $OUT/doom-ref"
