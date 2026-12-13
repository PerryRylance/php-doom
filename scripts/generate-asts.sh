#!/usr/bin/env bash
#
# Dumps a clang JSON AST for every linuxdoom translation unit.
#
# CLANG    clang binary to use (default: clang). The JSON AST format changes
#          between clang releases, so the Dockerfile pins this.
# AST_DIR  output directory (default: build/ast)
#
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$ROOT"

CLANG="${CLANG:-clang}"
AST_DIR="${AST_DIR:-build/ast}"
SRC="external/doom/linuxdoom-1.10"

mkdir -p "$AST_DIR"

RESOURCE_DIR="$("$CLANG" -print-resource-dir)"

echo "Using $("$CLANG" --version | head -n 1)"

failed=0

for file in "$SRC"/*.c; do
    base="$(basename "$file" .c)"

    echo "AST: $base"

    # NB: clang exits non-zero on semantic errors even when it has dumped a usable AST,
    # so judge the result by what was written rather than by the exit code alone.
    if ! "$CLANG" \
        -g -Wall -Wno-implicit-int \
        -DNORMALUNIX -DLINUX \
        -I"$SRC/include" \
        -I/usr/include \
        -I/usr/include/x86_64-linux-gnu \
        -I/usr/include/X11 \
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
