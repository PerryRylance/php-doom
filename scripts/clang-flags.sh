#!/usr/bin/env bash
#
# Prints, one per line, the clang arguments that say how linuxdoom is compiled: the target, the defines and
# the include paths (and -Wno-implicit-int, which is an error in clang 18 and Doom relies on it). The AST dump and the layout probes both use these, so that they can't disagree about
# the target or the defines (which is how struct sizes would silently come out wrong).
#
# CLANG    clang binary to use (default: clang)
# TARGET   target triple (default: i386-linux-gnu). See docs/CONVENTIONS.md:
#          the whole project uses a 32-bit ABI, do not change this lightly.
#
# NB: Don't add -I paths for system headers. Clang picks the multiarch include
# directory from the target, and a hardcoded x86_64 one gives wrong layouts.
#
set -euo pipefail


CLANG="${CLANG:-clang}"
TARGET="${TARGET:-i386-linux-gnu}"
SRC="external/doom/linuxdoom-1.10"

echo "--target=$TARGET"
echo "-Wno-implicit-int"
echo "-DNORMALUNIX"
echo "-DLINUX"
echo "-I$SRC/include"
echo "-isystem"
echo "$("$CLANG" -print-resource-dir)/include"
