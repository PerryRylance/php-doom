#!/usr/bin/env bash
#
# Dumps a clang JSON AST for every linuxdoom translation unit.
#
# CLANG    clang binary to use (default: clang). The JSON AST format changes
#          between clang releases, so the Dockerfile pins this.
# AST_DIR  output directory (default: build/ast)
# TARGET   target triple (default: i386-linux-gnu). See docs/CONVENTIONS.md:
#          the whole project uses a 32-bit ABI, do not change this lightly.
#
# NB: Don't add -I paths for system headers. Clang picks the multiarch include
# directory from the target, and a hardcoded x86_64 one gives wrong layouts.
#
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$ROOT"

CLANG="${CLANG:-clang}"
AST_DIR="${AST_DIR:-build/ast}"
TARGET="${TARGET:-i386-linux-gnu}"
SRC="external/doom/linuxdoom-1.10"

mkdir -p "$AST_DIR"

RESOURCE_DIR="$("$CLANG" -print-resource-dir)"

echo "Using $("$CLANG" --version | head -n 1), target $TARGET"

# Fail early, with a useful message, if the target's system headers are missing
if ! echo '#include <stdio.h>' | "$CLANG" --target="$TARGET" -fsyntax-only -x c - 2> /dev/null; then
    echo "Cannot compile for $TARGET: 32-bit system headers are missing." >&2
    echo "On Debian/Ubuntu: sudo apt install gcc-multilib" >&2
    exit 1
fi

failed=0

for file in "$SRC"/*.c; do
    base="$(basename "$file" .c)"

    echo "AST: $base"

    # NB: clang exits non-zero on semantic errors even when it has dumped a usable AST,
    # so judge the result by what was written rather than by the exit code alone.
    if ! "$CLANG" \
        --target="$TARGET" \
        -g -Wall -Wno-implicit-int \
        -DNORMALUNIX -DLINUX \
        -I"$SRC/include" \
        -isystem "$RESOURCE_DIR/include" \
        -Xclang -ast-dump=json \
        -fsyntax-only \
        "$file" > "$AST_DIR/$base.ast.json"; then
        echo "  clang reported errors for $base" >&2
        failed=$((failed + 1))
    fi

    if [ ! -s "$AST_DIR/$base.ast.json" ]; then
        echo "  no AST produced for $base" >&2
        exit 1
    fi
done

echo "Done ($failed translation units had clang errors)"
