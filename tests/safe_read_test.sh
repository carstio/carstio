#!/usr/bin/env bash
set -Eeuo pipefail

reader=${CARSTIO_SAFE_READ_BIN:-/usr/local/bin/carstio-safe-read}
tmp=$(mktemp -d)
trap 'rm -rf "$tmp"' EXIT

expect_refused() {
    if "$reader" "$@" >/dev/null 2>&1; then
        echo "safe reader accepted an unsafe path: $*" >&2
        exit 1
    fi
}

mkdir -p "$tmp/root/android/res" "$tmp/outside"
printf public > "$tmp/root/android/res/file.txt"
printf secret > "$tmp/outside/secret.txt"

test "$("$reader" "$tmp/root" android/res/file.txt)" = public

ln -s "$tmp/outside/secret.txt" "$tmp/root/android/res/link.txt"
expect_refused "$tmp/root" android/res/link.txt

ln -s "$tmp/outside" "$tmp/root/android/link-dir"
expect_refused "$tmp/root" android/link-dir/secret.txt

ln "$tmp/outside/secret.txt" "$tmp/root/android/res/hardlink.txt"
expect_refused "$tmp/root" android/res/hardlink.txt

expect_refused "$tmp/root" ../outside/secret.txt

printf 'Safe reader tests passed.\n'
