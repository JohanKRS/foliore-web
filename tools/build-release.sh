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
cp -R index.php .htaccess .user.ini LICENSE app assets "$out/"
mkdir "$out/data"
cp data/.htaccess data/index.html data/web.config "$out/data/"
# About shows libmobi's notice, which says where its sources are.
mkdir -p "$out/third-party/libmobi"
cp third-party/libmobi/INTEGRATION.txt "$out/third-party/libmobi/"
find "$out" \( -name '.DS_Store' -o -name '*.sqlite*' -o -name 'config.php' -o -name 'google-client.php' \) -delete

# The Google sign-in of the official releases. The "desktop app" client's
# secret is not confidential to Google, but it stays out of the repository:
# GitHub Actions passes it in from the repository's secrets.
if [[ -n "${GOOGLE_CLIENT_ID:-}" && -n "${GOOGLE_CLIENT_SECRET:-}" ]]; then
  php -r 'echo "<?php\n\n// Google sign-in of the Foliore Web releases (written by tools/build-release.sh).\nreturn ", var_export(["client_id" => getenv("GOOGLE_CLIENT_ID"), "client_secret" => getenv("GOOGLE_CLIENT_SECRET")], true), ";\n";' > "$out/app/google-client.php"
  echo "Included the Google client"
elif [[ "${REQUIRE_GOOGLE_CLIENT:-}" == "1" ]]; then
  echo "GOOGLE_CLIENT_ID and GOOGLE_CLIENT_SECRET are missing: add them to the repository's Actions secrets" >&2
  exit 1
fi

# The Docker folder: the server folder plus what builds the image (which then
# includes the Google sign-in above), the docs and the LGPL sources.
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

echo "Built dist/$name-$version.zip and dist/$name-docker-$version.zip"
