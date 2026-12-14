#!/usr/bin/env bash
#
# Plays one demo through the reference build, headless, and writes the trace (see reference/README.md).
#
#   scripts/run-reference.sh <demo> [trace file]       e.g. demo1, or a path to a .lmp, or `attract` for no demo
#
# PHPDOOM_INPUT=<file> types keys and PHPDOOM_STOP_TIC=<n> ends the run after that tic (see reference/i_video.c, harness.c)
#
# WAD  the IWAD (default: DOOM.WAD, which is the Ultimate Doom one and is not in the repository or the image:
#      mount it, e.g. docker run -v "$PWD/DOOM.WAD:/app/DOOM.WAD:ro" ...)
# TRACE_DIR is where the trace goes if none is given (default: build/reference/traces)
#
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$ROOT"

DEMO="${1:?usage: run-reference.sh <demo> [trace file]}"
WAD="${WAD:-DOOM.WAD}"
TRACE="${2:-${TRACE_DIR:-build/reference/traces}/$(basename "$DEMO" .lmp).trace}"

[ -f "$WAD" ] || { echo "No WAD at $WAD. Mount it, or set WAD=" >&2; exit 1; }
[ -x build/reference/doom-ref ] || bash scripts/build-reference.sh >&2

mkdir -p "$(dirname "$TRACE")"
TRACE="$(cd "$(dirname "$TRACE")" && pwd)/$(basename "$TRACE")"

# NB: It runs in a directory of its own, so a relative path has to be made absolute first
[ -z "${PHPDOOM_INPUT:-}" ] || export PHPDOOM_INPUT="$(realpath "$PHPDOOM_INPUT")"

RUN="$(mktemp -d)"
trap 'rm -rf "$RUN"' EXIT

# NB: The game looks for its WAD by name. doomu.wad is how it knows the Ultimate Doom's fourth episode is there
ln -s "$(realpath "$WAD")" "$RUN/doomu.wad"

if [ "$DEMO" = attract ]; then
    # NB: No demo: the game as it starts (the title, the demos, the credits). Keys come from PHPDOOM_INPUT, and it ends at PHPDOOM_STOP_TIC
    ARGS=()
elif [ -f "$DEMO" ]; then
    ARGS=(-playdemo "$(realpath "$DEMO")")
else
    ARGS=(-playdemo "$DEMO")
fi

cd "$RUN"

DOOMWADDIR="$RUN" HOME="$RUN" PHPDOOM_TRACE="$TRACE" \
    "$ROOT/build/reference/doom-ref" ${ARGS[@]+"${ARGS[@]}"} -config "$RUN/doom.cfg" > "$RUN/stdout.txt" 2>&1 || {
        echo "The reference failed:" >&2
        tail -n 20 "$RUN/stdout.txt" >&2
        exit 1
    }

echo "$(basename "$TRACE"): $(grep -c '^T ' "$TRACE") tics, $(grep -c '^F ' "$TRACE") frames, state hash $(grep '^T ' "$TRACE" | sha256sum | cut -c1-16)"
