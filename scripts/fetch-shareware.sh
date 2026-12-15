#!/usr/bin/env bash
#
# Downloads the shareware IWAD (Doom v1.9's doom1.wad, the first episode, which id Software made free to share) to <directory>/doom1.wad,
# and checks it is exactly the file it should be. This is what the game falls back to when no DOOM.WAD is mounted (see docs/PLAYING.md).
# The Dockerfile runs it, so the image has it and the build fails if the download isn't right.
#
#   scripts/fetch-shareware.sh <directory>
#
# SHAREWARE_URL replaces where it is fetched from (for tests, and for a mirror); what it must be does not change, so a file from
# anywhere is checked against the same hashes. Nothing is left in the directory unless every check passed.
#
set -euo pipefail

# NB: A fixed commit, so the file can't change under us; and the hashes are what says it is the right one wherever it came from
URL="${SHAREWARE_URL:-https://raw.githubusercontent.com/Doom-Utils/shareware-collection/6591a922701e5769b32278e9c555b1bf93f5714c/Doom%201.9/doom1.wad}"

# Doom v1.9 shareware DOOM1.WAD. The size, MD5 and SHA-1 are the published ones (libretro-database's DOOM.dat, "Doom (v1.9) (Demo)");
# v1.8's file is the same size, with MD5 5f4eb849b1af12887dec04a2a12e5e62, so size is not enough. The SHA-256 was taken from a file
# that matched all three
SIZE=4196020
MD5=f0cefca49926d00903cf57551d901abe
SHA1=5b2e249b9c5133ec987b3ea77596381dc0d6bc1d
SHA256=1d7d43be501e67d927e415e0b8f3e29c3bf33075e859721816f652a526cac771

DIR="${1:?usage: fetch-shareware.sh <directory>}"
TMP="$(mktemp)"
trap 'rm -f "$TMP"' EXIT

fail() {
    echo "fetch-shareware: $1" >&2
    exit 1
}

# NB: curl handles file:// as well as https://, which is how the tests give it something else to fetch
curl --fail --silent --show-error --location --max-time 300 --output "$TMP" "$URL" || fail "couldn't download $URL"

[ "$(stat -c %s "$TMP")" = "$SIZE" ] || fail "$URL is $(stat -c %s "$TMP") bytes, not $SIZE"
[ "$(md5sum "$TMP" | cut -d' ' -f1)" = "$MD5" ] || fail "$URL is not the Doom v1.9 shareware IWAD (MD5 differs)"
[ "$(sha1sum "$TMP" | cut -d' ' -f1)" = "$SHA1" ] || fail "$URL is not the Doom v1.9 shareware IWAD (SHA-1 differs)"
[ "$(sha256sum "$TMP" | cut -d' ' -f1)" = "$SHA256" ] || fail "$URL is not the Doom v1.9 shareware IWAD (SHA-256 differs)"

mkdir -p "$DIR"
install -m 0644 "$TMP" "$DIR/doom1.wad"

echo "fetch-shareware: $DIR/doom1.wad ($SIZE bytes, sha256 $SHA256)"
