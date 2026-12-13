#!/usr/bin/env bash
#
# Checks the reference: every built-in demo is played twice and must give byte-identical traces (determinism), and
# the result is compared with reference/expected.txt (regression). With --update, writes expected.txt instead.
#
#   scripts/verify-reference.sh [--update]
#
# Needs the WAD (see scripts/run-reference.sh).
#
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$ROOT"

EXPECTED=reference/expected.txt
DEMOS=(demo1 demo2 demo3 demo4)
OUT="$(mktemp -d)"
trap 'rm -rf "$OUT"' EXIT

[ -x build/reference/doom-ref ] || bash scripts/build-reference.sh >&2

actual=""
failed=0

for demo in "${DEMOS[@]}"; do
    bash scripts/run-reference.sh "$demo" "$OUT/$demo.a" > /dev/null
    bash scripts/run-reference.sh "$demo" "$OUT/$demo.b" > /dev/null

    if ! cmp -s "$OUT/$demo.a" "$OUT/$demo.b"; then
        echo "$demo: NOT DETERMINISTIC (two runs differ)" >&2
        failed=1
        continue
    fi

    tics="$(grep -c '^T ' "$OUT/$demo.a")"
    frames="$(grep -c '^F ' "$OUT/$demo.a")"
    hash="$(sha256sum "$OUT/$demo.a" | cut -d' ' -f1)"

    echo "$demo: $tics tics, $frames frames, deterministic"
    actual+="$demo $tics $frames $hash"$'\n'
done

[ "$failed" -eq 0 ] || exit 1

if [ "${1:-}" = "--update" ]; then
    printf '%s' "$actual" > "$EXPECTED"
    echo "Wrote $EXPECTED"
    exit 0
fi

if [ ! -f "$EXPECTED" ]; then
    echo "No $EXPECTED to compare with. Run with --update to make it." >&2
    exit 1
fi

if [ "$actual" != "$(cat "$EXPECTED")"$'\n' ]; then
    echo "The traces differ from $EXPECTED:" >&2
    diff <(cat "$EXPECTED") <(printf '%s' "$actual") >&2 || true
    exit 1
fi

echo "All traces match $EXPECTED"
