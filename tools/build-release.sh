#!/usr/bin/env bash
# Builds the two ZIPs of a release, with their SHA-256 and the release notes
# taken from CHANGELOG.md:
#
#   dist/foliore-web-<version>.zip         only what runs on the server: the
#                                          folder people upload
#   dist/foliore-web-docker-<version>.zip  the same plus the Docker files, the
#                                          README, the changelog and libmobi's
#                                          sources (LGPL)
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
rm -rf dist
mkdir -p dist/server/$name dist/docker

# The server folder: the code, its licenses and the files that protect it.
out="dist/server/$name"
cp -R index.php .htaccess .user.ini LICENSE favicon.ico app assets "$out/"
mkdir "$out/data"
cp data/.htaccess data/index.html data/web.config "$out/data/"
# About shows libmobi's notice, which says where its sources are.
mkdir -p "$out/third-party/libmobi"
cp third-party/libmobi/INTEGRATION.txt "$out/third-party/libmobi/"
find "$out" \( -name '.DS_Store' -o -name '*.sqlite*' -o -name 'config.php' -o -name 'google-client.php' \) -delete
# The oldest PHP this version runs on, from app/bootstrap.php (80100 is 8.1).
php_id=$(sed -n 's/.*PHP_VERSION_ID < \([0-9]*\).*/\1/p' app/bootstrap.php)
php_min="$((php_id / 10000)).$((php_id / 100 % 100))"
# The list of the release's files, for Settings › Updates (tools/release-manifest.php).
php tools/release-manifest.php "$out" "$version" "$php_min"

# The Docker folder: the server folder plus what builds the image, the docs
# and the LGPL sources.
cp -R "$out" dist/docker/
cp -R README.md CHANGELOG.md Dockerfile compose.yaml .dockerignore docker "dist/docker/$name/"
rm -rf "dist/docker/$name/third-party/libmobi"
cp -R third-party/libmobi "dist/docker/$name/third-party/"
find "dist/docker/$name" -name '.DS_Store' -delete

(cd dist/server && zip -qr9X "../$name-$version.zip" "$name")
(cd dist/docker && zip -qr9X "../$name-docker-$version.zip" "$name")
(cd dist && sha256sum "$name-$version.zip" > "$name-$version.zip.sha256")
(cd dist && sha256sum "$name-docker-$version.zip" > "$name-docker-$version.zip.sha256")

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
# Settings › Updates reads this line (hidden on GitHub) before offering the version.
printf '\n<!-- foliore-web: php>=%s -->\n' "$php_min" >> dist/notes.md

echo "Built dist/$name-$version.zip and dist/$name-docker-$version.zip"
