#!/usr/bin/env bash
# SPDX-License-Identifier: LGPL-3.0-or-later
#
# Builds assets/vendor/libmobi/mobi.wasm, the MOBI/AZW3 reader that converts
# Kindle books to EPUB in the browser, from the unchanged libmobi sources in
# ../src and the adapter mobi_wasm.c next to this script.
#
# On Ubuntu 24.04:
#   sudo apt-get install clang-18 lld-18 wasi-libc libclang-rt-18-dev-wasm32
#   third-party/libmobi/foliore/build.sh          # writes the file
#   third-party/libmobi/foliore/build.sh --check  # compares with the committed file
#
# The same compiler and wasi-libc give the same bytes, which CI checks.
set -euo pipefail
here="$(cd "$(dirname "$0")" && pwd)"
root="$(cd "$here/../../.." && pwd)"
src="$here/../src"
target="$root/assets/vendor/libmobi/mobi.wasm"
cc="${CC:-clang-18}"
command -v "$cc" > /dev/null || cc=clang

work="$(mktemp -d)"
trap 'rm -rf "$work"' EXIT

flags=(--target=wasm32-wasi -O2 -std=c99 -D_POSIX_C_SOURCE=200809L -fvisibility=hidden
  "-ffile-prefix-map=$src=libmobi" "-ffile-prefix-map=$here=foliore")
# The app's CMake options, with miniz in place of the system zlib and without encryption.
mobi=(-DNDEBUG -DUSE_XMLWRITER -DUSE_MINIZ -DHAVE_STRDUP -DHAVE_UNISTD_H -DMOBI_INLINE=inline '-DPACKAGE_VERSION="0.12"')
for file in buffer compression debug index memory meta parse_rawml read structure util write opf xmlwriter; do
  "$cc" "${flags[@]}" "${mobi[@]}" -I"$src" -c "$src/$file.c" -o "$work/$file.o"
done
"$cc" "${flags[@]}" -DMINIZ_NO_STDIO -DMINIZ_NO_ZLIB_COMPATIBLE_NAMES -DMINIZ_NO_TIME -DMINIZ_NO_ARCHIVE_APIS \
  -DMINIZ_NO_ARCHIVE_WRITING_APIS -c "$src/miniz.c" -o "$work/miniz.o"
"$cc" "${flags[@]}" -Wall -Wextra -Werror -I"$src" -c "$here/mobi_wasm.c" -o "$work/mobi_wasm.o"
objects=()
for file in buffer compression debug index memory meta parse_rawml read structure util write opf xmlwriter miniz mobi_wasm; do
  objects+=("$work/$file.o")
done
"$cc" --target=wasm32-wasi -O2 -mexec-model=reactor -Wl,--strip-all -Wl,--max-memory=2147483648 \
  "${objects[@]}" -o "$work/mobi.wasm"

if [[ "${1:-}" == "--check" ]]; then
  if cmp -s "$work/mobi.wasm" "$target"; then
    echo "mobi.wasm matches its sources"
  else
    echo "assets/vendor/libmobi/mobi.wasm does not match its sources: run third-party/libmobi/foliore/build.sh" >&2
    exit 1
  fi
else
  mkdir -p "$(dirname "$target")"
  cp "$work/mobi.wasm" "$target"
  echo "Wrote assets/vendor/libmobi/mobi.wasm ($(wc -c < "$target") bytes)"
fi
