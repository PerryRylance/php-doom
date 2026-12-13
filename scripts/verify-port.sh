#!/usr/bin/env bash
#
# The port against the reference: every built-in demo is played through the original (native) and through the translated game,
# and the traces (state hash per tic, framebuffer hash per frame, every random number with its caller) must be identical.
#
#   scripts/verify-port.sh [demo...]       default: demo1 demo2 demo3 demo4
#
# Needs the WAD (see scripts/run-reference.sh) and the output of `composer build`.
#
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$ROOT"

DEMOS=("$@")
[ ${#DEMOS[@]} -gt 0 ] || DEMOS=(demo1 demo2 demo3 demo4)
OUT="$(mktemp -d)"
trap 'rm -rf "$OUT"' EXIT

[ -x build/reference/doom-ref ] || bash scripts/build-reference.sh >&2

failed=0

for demo in "${DEMOS[@]}"; do
    bash scripts/run-reference.sh "$demo" "$OUT/$demo.ref" > /dev/null 2>&1

    if ! php -d memory_limit=2G play.php "$demo" "$OUT/$demo.port" > /dev/null 2> "$OUT/$demo.err"; then
        echo "$demo: THE PORT STOPPED" >&2
        grep -v "pre-cached" "$OUT/$demo.err" | tail -12 >&2
        failed=1
        continue
    fi

    if php compare-traces.php "$OUT/$demo.ref" "$OUT/$demo.port" > "$OUT/$demo.cmp"; then
        echo "$demo: matches ($(grep -c '^T ' "$OUT/$demo.port") tics, $(grep -c '^F ' "$OUT/$demo.port") frames, $(wc -l < "$OUT/$demo.port") lines)"
    else
        echo "$demo: DIFFERS" >&2
        cat "$OUT/$demo.cmp" >&2
        failed=1
    fi
done

exit $failed
