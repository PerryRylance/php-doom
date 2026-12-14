#!/usr/bin/env bash
#
# The port against the reference: every built-in demo is played through the original (native) and through the translated game,
# and the traces (state hash per tic, framebuffer hash per frame, every random number with its caller) must be identical.
# The same is done for each scenario in tests/Fixtures/input/: keys typed into the game as it starts (a file of `call down|up key`
# lines, which both the reference and the port read; its `# stop: N` line says after which tic to end), which is what proves that
# keyboard input does the same thing in both.
#
#   scripts/verify-port.sh [demo...]       default: demo1 demo2 demo3 demo4, and the scenarios (none if demos are named)
#
# Needs the WAD (see scripts/run-reference.sh) and the output of `composer build`.
#
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$ROOT"

DEMOS=("$@")
SCENARIOS=()

if [ ${#DEMOS[@]} -eq 0 ]; then
    DEMOS=(demo1 demo2 demo3 demo4)
    SCENARIOS=(tests/Fixtures/input/*.input)
fi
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

for scenario in ${SCENARIOS[@]+"${SCENARIOS[@]}"}; do
    name="input $(basename "$scenario" .input)"
    stop="$(sed -n 's/^# stop: *\([0-9]*\).*/\1/p' "$scenario" | head -1)"

    [ -n "$stop" ] || { echo "$name: no '# stop: N' line in $scenario" >&2; failed=1; continue; }

    PHPDOOM_INPUT="$scenario" PHPDOOM_STOP_TIC="$stop" bash scripts/run-reference.sh attract "$OUT/scenario.ref" > /dev/null 2>&1

    if ! PHPDOOM_INPUT="$scenario" PHPDOOM_STOP_TIC="$stop" php -d memory_limit=2G play.php attract "$OUT/scenario.port" > /dev/null 2> "$OUT/scenario.err"; then
        echo "$name: THE PORT STOPPED" >&2
        grep -v "pre-cached" "$OUT/scenario.err" | tail -12 >&2
        failed=1
        continue
    fi

    if php compare-traces.php "$OUT/scenario.ref" "$OUT/scenario.port" > "$OUT/scenario.cmp"; then
        echo "$name: matches ($(grep -c '^T ' "$OUT/scenario.port") tics, $(grep -c '^F ' "$OUT/scenario.port") frames, $(wc -l < "$OUT/scenario.port") lines)"
    else
        echo "$name: DIFFERS" >&2
        cat "$OUT/scenario.cmp" >&2
        failed=1
    fi
done

exit $failed
