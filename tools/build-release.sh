#!/usr/bin/env bash
# Builds dist/foliore-web-<version>.zip, the folder people upload to their
# server, plus its SHA-256 and the release notes taken from CHANGELOG.md.
#
#   tools/build-release.sh            # uses the version in app/src/Version.php
#   tools/build-release.sh 0.1.0      # also checks that it matches
set -euo pipefail
cd "$(dirname "$0")/.."

version=$(php -r 'require "app/src/Version.php"; echo Foliore\Version::VERSION;')
if [[ $# -gt 0 && "$1" != "$version" ]]; then
  echo "Version mismatch: tag says $1, app/src/Version.php says $version" >&2
  exit 1
fi

name=foliore-web
out="dist/$name"
rm -rf dist
mkdir -p "$out"
cp -R index.php .htaccess .user.ini LICENSE README.md CHANGELOG.md app assets "$out/"
mkdir "$out/data"
cp data/.htaccess data/index.html data/web.config "$out/data/"
find "$out" \( -name '.DS_Store' -o -name '*.sqlite*' -o -name 'config.php' \) -delete

(cd dist && zip -qr9X "$name-$version.zip" "$name")
(cd dist && sha256sum "$name-$version.zip" > "$name-$version.zip.sha256")

# Release notes: the CHANGELOG section for this version. A tagged release
# must have one; a test build falls back to the Unreleased section.
notes() {
  awk -v version="$1" '
    index($0, "## [" version "]") == 1 { printing = 1; next }
    printing && /^## / { exit }
    printing { print }
  ' CHANGELOG.md
}
notes "$version" > dist/notes.md
if [[ ! -s dist/notes.md ]]; then
  if [[ $# -gt 0 ]]; then
    echo "CHANGELOG.md has no section for $version" >&2
    exit 1
  fi
  notes Unreleased > dist/notes.md
fi

echo "Built dist/$name-$version.zip"
