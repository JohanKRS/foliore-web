#!/usr/bin/env bash
# Builds the Docker image and checks it end to end: installs through the API,
# imports a small EPUB, then starts a new container on the same volume and
# finds the library again. CI runs it on the unzipped Docker ZIP; it
# needs docker, curl and python3.
#
#   tools/docker-smoke.sh [folder to build, by default this repository]
set -euo pipefail
context="$(cd "${1:-$(dirname "$0")/..}" && pwd)"

image=foliore-web:smoke
name=foliore-smoke
volume=foliore-smoke
port="${PORT:-8090}"
base="http://127.0.0.1:$port"
work="$(mktemp -d)"
cleanup() {
  docker rm -f "$name" > /dev/null 2>&1 || true
  docker volume rm "$volume" > /dev/null 2>&1 || true
  rm -rf "$work"
}
trap cleanup EXIT
fail() { echo "FAIL: $*" >&2; docker logs "$name" 2>&1 | tail -20 >&2 || true; exit 1; }

# shellcheck disable=SC2086 # extra build options, such as a proxy, are words
docker build ${DOCKER_BUILD_OPTIONS:-} -t "$image" "$context"

start() {
  docker run -d --name "$name" -p "127.0.0.1:$port:80" -v "$volume:/var/lib/foliore" "$@" "$image" > /dev/null
  for _ in $(seq 1 30); do
    curl -fs -o /dev/null "$base/" && return 0
    sleep 1
  done
  fail "the container does not answer"
}
csrf=''
api() {
  local method=$1 route=$2
  shift 2
  curl -fsS -X "$method" -b "$work/cookies" -c "$work/cookies" -H 'X-Foliore-Request: 1' -H "X-Foliore-CSRF: $csrf" "$@" "$base/index.php?api=$route"
}
field() { python3 -c "import json, sys; print(json.load(sys.stdin)$1)"; }

start

echo "Installer"
requirements="$(api GET install/requirements)"
[[ "$(field "['ok']" <<< "$requirements")" == True ]] || fail "requirements not met: $requirements"
[[ "$(field "['dataDir']" <<< "$requirements")" == /var/lib/foliore/data ]] || fail "the data folder is not in the volume"
installed="$(api POST install/finish -H 'Content-Type: application/json' \
  -d '{"password":"smoke test password","passwordConfirm":"smoke test password","dataDir":"","language":"en","theme":"system"}')"
csrf="$(field "['csrf']" <<< "$installed")"
docker exec "$name" test -f /var/lib/foliore/config.php || fail "config.php is not in the volume"
docker exec "$name" test -f /var/lib/foliore/data/foliore.sqlite || fail "the database is not in the volume"
docker exec "$name" test ! -e /var/www/html/config.php || fail "config.php was written next to the code"
if docker exec -u www-data "$name" touch /var/www/html/written 2> /dev/null; then fail "the web server can write to the code"; fi

echo "Import"
python3 - "$work/book.epub" <<'PY'
import sys, zipfile
files = {
    'META-INF/container.xml': '<?xml version="1.0"?><container version="1.0" xmlns="urn:oasis:names:tc:opendocument:xmlns:container"><rootfiles><rootfile full-path="OEBPS/content.opf" media-type="application/oebps-package+xml"/></rootfiles></container>',
    'OEBPS/content.opf': '<?xml version="1.0" encoding="UTF-8"?><package xmlns="http://www.idpf.org/2007/opf" version="3.0" unique-identifier="id"><metadata xmlns:dc="http://purl.org/dc/elements/1.1/"><dc:identifier id="id">urn:uuid:7d1c2a8e-0b1f-4a51-9f4e-1d2c3b4a5f60</dc:identifier><dc:title>Docker Smoke</dc:title><dc:creator>Foliore</dc:creator><dc:language>en</dc:language><meta property="dcterms:modified">2026-01-01T00:00:00Z</meta></metadata><manifest><item id="nav" href="nav.xhtml" media-type="application/xhtml+xml" properties="nav"/><item id="c1" href="c1.xhtml" media-type="application/xhtml+xml"/></manifest><spine><itemref idref="c1"/></spine></package>',
    'OEBPS/nav.xhtml': '<?xml version="1.0" encoding="UTF-8"?><html xmlns="http://www.w3.org/1999/xhtml" xmlns:epub="http://www.idpf.org/2007/ops"><head><title>Contents</title></head><body><nav epub:type="toc"><ol><li><a href="c1.xhtml">One</a></li></ol></nav></body></html>',
    'OEBPS/c1.xhtml': '<?xml version="1.0" encoding="UTF-8"?><html xmlns="http://www.w3.org/1999/xhtml"><head><title>One</title></head><body><p>Hello from the container.</p></body></html>',
}
with zipfile.ZipFile(sys.argv[1], 'w') as book:
    book.writestr(zipfile.ZipInfo('mimetype'), 'application/epub+zip', compress_type=zipfile.ZIP_STORED)
    for path, text in files.items():
        book.writestr(path, text, compress_type=zipfile.ZIP_DEFLATED)
PY
size="$(wc -c < "$work/book.epub" | tr -d ' ')"
upload="$(api POST uploads/start -H 'Content-Type: application/json' -d "{\"name\":\"smoke.epub\",\"size\":$size}" | field "['id']")"
api POST "uploads/part&id=$upload&offset=0" -H 'Content-Type: application/octet-stream' --data-binary "@$work/book.epub" > /dev/null
api POST uploads/finish -H 'Content-Type: application/json' -d "{\"id\":\"$upload\"}" > /dev/null
[[ "$(api GET books | field "['books'][0]['title']")" == 'Docker Smoke' ]] || fail "the book is not in the library"

echo "New container, same volume"
docker rm -f "$name" > /dev/null
rm -f "$work/cookies"
csrf=''
start -e FOLIORE_TRUSTED_PROXIES=172.16.0.0/12
docker exec "$name" grep -q 'RemoteIPInternalProxy 172.16.0.0/12' /etc/apache2/conf-enabled/foliore-proxies.conf || fail "the proxy setting was not applied"
api POST auth/login -H 'Content-Type: application/json' -d '{"username":"admin","password":"smoke test password"}' > /dev/null
[[ "$(api GET books | field "['books'][0]['title']")" == 'Docker Smoke' ]] || fail "the library was not kept"

echo "Docker image OK"
