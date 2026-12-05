#!/usr/bin/env python3
"""Mirrors Wiktionary's StarDict dictionaries for Foliore Web.

The dictionaries come from xxyzz/wiktionary_stardict (the same ones KOReader
lists), built from Wiktionary every week or so, as .tar.zst files. PHP on a
shared host cannot unpack zstd, so this script repacks each one as a ZIP
and publishes it, with a catalog.json that lists them, on this repository's
"dictionaries" release. The server downloads from there (see
app/src/Dictionary/Catalog.php).

Only the dictionaries whose definitions are in one of Foliore's languages
are mirrored. The release is a prerelease that is never "latest", so neither
the updater nor the website take it for a version of Foliore.

Usage: mirror.py [--force] [--only ID,ID] [--out DIR] [--dry-run]
Needs: zstandard (pip), and gh with GH_TOKEN unless --dry-run.
"""

from __future__ import annotations

import argparse
import concurrent.futures
import datetime
import hashlib
import json
import os
import re
import shutil
import subprocess
import sys
import tarfile
import tempfile
import time
import urllib.request
import zipfile

import zstandard

SOURCE = 'xxyzz/wiktionary_stardict'
TAG = 'dictionaries'
DEFINITIONS = ('en', 'pt', 'es', 'fr', 'de', 'it', 'ja', 'zh')
FORMAT = 1
ID = re.compile(r'^[a-z]{2,3}(?:-[a-z]{2,3})*$')
MAX_UNPACKED = 1024 * 1024 * 1024  # no dictionary comes near; a damaged archive could
STORED = ('.dict.dz', '.png', '.jpg', '.jpeg', '.gif', '.webp')


def main() -> int:
    parser = argparse.ArgumentParser()
    parser.add_argument('--force', action='store_true', help='repack even if the catalog has this source release')
    parser.add_argument('--only', default='', help='comma-separated ids, for a trial')
    parser.add_argument('--out', default='', help='keep the ZIPs and catalog here')
    parser.add_argument('--dry-run', action='store_true', help='do not touch the GitHub release')
    parser.add_argument('--repository', default=os.environ.get('GITHUB_REPOSITORY', 'JohanKRS/foliore-web'))
    args = parser.parse_args()

    source = github_json(f'https://api.github.com/repos/{SOURCE}/releases/latest')
    release = source['tag_name']
    wanted = {}
    for asset in source['assets']:
        name = asset['name']
        if not name.endswith('.tar.zst'):
            continue
        id_ = name[:-len('.tar.zst')]
        words, _, definitions = id_.rpartition('-')
        if words and definitions in DEFINITIONS and ID.match(id_):
            wanted[id_] = asset
    if args.only:
        only = set(args.only.split(','))
        wanted = {k: v for k, v in wanted.items() if k in only}
    print(f'{SOURCE} {release}: {len(wanted)} dictionaries with definitions in {", ".join(DEFINITIONS)}')

    current = None if args.dry_run else ensure_release(args.repository)
    old = current_catalog(current) if current is not None else None
    if old and old.get('format') != FORMAT:
        old = None
    if old and not args.force and not args.only and old.get('source', {}).get('release') == release:
        print(f'The catalog already has {release}; nothing to do.')
        return 0

    out = args.out or tempfile.mkdtemp(prefix='dictionaries-')
    os.makedirs(out, exist_ok=True)
    entries = []
    failed = []

    def one(id_: str) -> dict | None:
        for attempt in range(3):
            try:
                entry = repack(id_, wanted[id_]['browser_download_url'], out)
                if not args.dry_run:
                    gh('release', 'upload', TAG, os.path.join(out, f'{id_}.zip'), '--clobber', '-R', args.repository)
                    os.remove(os.path.join(out, f'{id_}.zip'))
                return entry
            except Exception as error:  # noqa: BLE001 - one bad dictionary must not stop the others
                print(f'{id_}: {error} (attempt {attempt + 1})', file=sys.stderr)
                time.sleep(5 * (attempt + 1))
        return None

    with concurrent.futures.ThreadPoolExecutor(max_workers=4) as pool:
        for id_, entry in zip(sorted(wanted), pool.map(one, sorted(wanted))):
            if entry is None:
                failed.append(id_)
            else:
                entries.append(entry)
                print(f'{id_}: {entry["entries"]} entries, {entry["size"] // 1024} KB')

    catalog = {
        'format': FORMAT,
        'source': {
            'repository': SOURCE,
            'release': release,
            'license': 'Wiktionary content: CC BY-SA 4.0; dictionaries: GPL-3.0-or-later',
        },
        'updated': datetime.date.today().isoformat(),
        'dictionaries': sorted(entries, key=lambda e: e['id']),
    }
    if args.only and old:
        # A trial replaces only its own dictionaries in the catalog.
        done = {e['id'] for e in entries}
        catalog['source'] = old['source']
        catalog['dictionaries'] = sorted([e for e in old['dictionaries'] if e['id'] not in done] + entries, key=lambda e: e['id'])
    catalog_path = os.path.join(out, 'catalog.json')
    with open(catalog_path, 'w', encoding='utf-8') as file:
        json.dump(catalog, file, ensure_ascii=False, separators=(',', ':'))
    if failed:
        print(f'Failed: {", ".join(failed)}', file=sys.stderr)
    if args.dry_run:
        print(f'Catalog and ZIPs in {out}')
        return 1 if failed else 0
    if failed and len(failed) > len(wanted) // 10:
        print('Too many failures; the catalog was not replaced.', file=sys.stderr)
        return 1
    gh('release', 'upload', TAG, catalog_path, '--clobber', '-R', args.repository)
    if args.only:
        return 1 if failed else 0
    # Dictionaries that left the source go too, after the catalog no longer lists them.
    keep = {f'{e["id"]}.zip' for e in entries} | {'catalog.json'} | {f'{i}.zip' for i in failed}
    for asset in release_assets(args.repository, current['id']):
        if asset['name'] not in keep:
            gh('release', 'delete-asset', TAG, asset['name'], '--yes', '-R', args.repository)
    if not args.out:
        shutil.rmtree(out, ignore_errors=True)
    return 1 if failed else 0


def repack(id_: str, url: str, out: str) -> dict:
    """Downloads one .tar.zst and writes <id>.zip: the StarDict files and the res/ folder, nothing else."""
    work = tempfile.mkdtemp(prefix=f'{id_}-', dir=out)
    try:
        archive = os.path.join(work, 'source.tar.zst')
        download(url, archive)
        files = {}
        total = 0
        with open(archive, 'rb') as raw, zstandard.ZstdDecompressor().stream_reader(raw) as stream, \
                tarfile.open(fileobj=stream, mode='r|') as tar:
            for member in tar:
                name = member.name.lstrip('./')
                if member.isdir():
                    continue
                if not member.isfile():
                    raise ValueError(f'{name} is not a plain file')
                if not allowed(id_, name):
                    continue
                total += member.size
                if total > MAX_UNPACKED:
                    raise ValueError('too large')
                target = os.path.join(work, 'files', name)
                os.makedirs(os.path.dirname(target), exist_ok=True)
                with tar.extractfile(member) as source, open(target, 'wb') as copy:
                    shutil.copyfileobj(source, copy)
                files[name] = target
        for required in (f'{id_}.ifo', f'{id_}.idx'):
            if required not in files:
                raise ValueError(f'{required} is missing')
        if f'{id_}.dict.dz' not in files and f'{id_}.dict' not in files:
            raise ValueError('the .dict file is missing')
        info = ifo(files[f'{id_}.ifo'])
        zip_path = os.path.join(out, f'{id_}.zip')
        with zipfile.ZipFile(zip_path, 'w') as archive_out:
            for name in sorted(files):
                method = zipfile.ZIP_STORED if name.lower().endswith(STORED) else zipfile.ZIP_DEFLATED
                archive_out.write(files[name], name, compress_type=method, compresslevel=9 if method == zipfile.ZIP_DEFLATED else None)
        digest = hashlib.sha256()
        with open(zip_path, 'rb') as file:
            for block in iter(lambda: file.read(1 << 20), b''):
                digest.update(block)
        words, _, definitions = id_.rpartition('-')
        return {
            'id': id_,
            'words': words,
            'definitions': definitions,
            'name': info.get('bookname', id_),
            'entries': int(info.get('wordcount', '0') or 0),
            'forms': int(info.get('synwordcount', '0') or 0),
            'bytes': total,
            'size': os.path.getsize(zip_path),
            'sha256': digest.hexdigest(),
            'date': info.get('date', ''),
        }
    finally:
        shutil.rmtree(work, ignore_errors=True)


def allowed(id_: str, name: str) -> bool:
    """The dictionary's own files at the top, and its pictures under res/."""
    if '/' not in name:
        return name in {f'{id_}{ext}' for ext in ('.ifo', '.idx', '.syn', '.dict.dz', '.dict', '.css')}
    folder, _, rest = name.partition('/')
    return folder == 'res' and '/' not in rest and re.match(r'^[\w.-]+$', rest) is not None and not rest.startswith('.')


def ifo(path: str) -> dict:
    values = {}
    with open(path, encoding='utf-8', errors='replace') as file:
        for line in file:
            key, sep, value = line.rstrip('\r\n').partition('=')
            if sep:
                values[key.strip()] = value.strip()
    return values


def download(url: str, path: str) -> None:
    request = urllib.request.Request(url, headers={'User-Agent': 'foliore-web-dictionaries'})
    with urllib.request.urlopen(request, timeout=300) as answer, open(path, 'wb') as file:
        shutil.copyfileobj(answer, file, 1 << 20)


def github_json(url: str) -> dict:
    headers = {'Accept': 'application/vnd.github+json', 'User-Agent': 'foliore-web-dictionaries'}
    token = os.environ.get('GH_TOKEN') or os.environ.get('GITHUB_TOKEN')
    if token:
        headers['Authorization'] = f'Bearer {token}'
    with urllib.request.urlopen(urllib.request.Request(url, headers=headers), timeout=60) as answer:
        return json.load(answer)


def gh(*args: str) -> str:
    return subprocess.run(['gh', *args], check=True, capture_output=True, text=True).stdout


RELEASE_BODY = ('Dictionaries for the reader of Foliore Web: the StarDict files of '
                f'[{SOURCE}](https://github.com/{SOURCE}) (GPL-3.0 or later), repacked as ZIP without changes. '
                'The definitions are [Wiktionary](https://www.wiktionary.org/)\'s, by its contributors, under '
                '[CC BY-SA 4.0](https://creativecommons.org/licenses/by-sa/4.0/). '
                'Not a version of Foliore: the server downloads these files when a dictionary is added in Settings.')


def ensure_release(repository: str) -> dict:
    """The "dictionaries" release, made the first time as a prerelease that is never "latest"; its text kept as above."""
    try:
        release = json.loads(gh('api', f'repos/{repository}/releases/tags/{TAG}'))
    except subprocess.CalledProcessError:
        return json.loads(gh('api', '-X', 'POST', f'repos/{repository}/releases', '-f', f'tag_name={TAG}', '-f', 'name=Dictionaries',
                             '-f', f'body={RELEASE_BODY}', '-F', 'prerelease=true', '-f', 'make_latest=false'))
    if release.get('body') != RELEASE_BODY:
        gh('api', '-X', 'PATCH', f'repos/{repository}/releases/{release["id"]}', '-f', f'body={RELEASE_BODY}')
    return release


def current_catalog(release: dict) -> dict | None:
    for asset in release.get('assets', []):
        if asset['name'] == 'catalog.json':
            try:
                with urllib.request.urlopen(asset['browser_download_url'], timeout=60) as answer:
                    return json.load(answer)
            except Exception:  # noqa: BLE001 - a missing or damaged catalog is made again
                return None
    return None


def release_assets(repository: str, release_id: int) -> list[dict]:
    assets = []
    for page in range(1, 20):
        batch = json.loads(gh('api', f'repos/{repository}/releases/{release_id}/assets?per_page=100&page={page}'))
        assets.extend(batch)
        if len(batch) < 100:
            break
    return assets


if __name__ == '__main__':
    sys.exit(main())
