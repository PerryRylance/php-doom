#!/usr/bin/env bash
#
# Applies patches/prep-doom.patch to the linuxdoom submodule.
# Safe to run repeatedly: does nothing if the patch is already applied.
#
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
DOOM="${DOOM_DIR:-$ROOT/external/doom}"
PATCH="$ROOT/patches/prep-doom.patch"

if [ ! -f "$DOOM/linuxdoom-1.10/doomdef.h" ]; then
    echo "linuxdoom source not found at $DOOM" >&2
    echo "Run: git submodule update --init --recursive" >&2
    exit 1
fi

cd "$DOOM"

if patch -p1 -R -f -s --dry-run < "$PATCH" > /dev/null 2>&1; then
    echo "prep-doom.patch already applied"
    exit 0
fi

if ! patch -p1 -N -s --dry-run < "$PATCH" > /dev/null 2>&1; then
    echo "prep-doom.patch does not apply cleanly to $DOOM" >&2
    echo "The submodule has local changes that conflict with it. Reset the submodule and retry." >&2
    exit 1
fi

patch -p1 -N -s < "$PATCH"
echo "Applied prep-doom.patch"
