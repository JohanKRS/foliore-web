# Updates

Settings › Updates updates Foliore Web in place from the repository's GitHub
releases, keeps a copy before each update, and goes back to one. The code is
in `app/src/Update/`; the routes are in `Api/UpdatesController.php`.

## Releases

- The list comes from `api.github.com/repos/JohanKRS/foliore-web/releases`
  (published releases tagged `vX.Y.Z`; drafts and pre-releases are skipped)
  and is kept in the main database's settings. GitHub is asked when an
  administrator checks, and by the daily check (`POST updates/daily`, which
  the page sends in the background when `state.updateCheckDue` says so; a
  failed daily check waits an hour). Unauthenticated, GitHub allows 60
  requests an hour per address.
- A release must carry `foliore-web-<version>.zip`. Its SHA-256 is GitHub's
  asset `digest`, or the `.sha256` file next to it; without either the
  release is not installed.
- The notes are the CHANGELOG section, in English. A hidden line
  `<!-- foliore-web: php>=8.1 -->`, which `tools/build-release.sh` adds from
  `app/bootstrap.php`, says the oldest PHP the release runs on.
- `app/release.json` (written by `tools/release-manifest.php`) lists each
  file of the release with its SHA-256. The updater uses the installed one to
  keep a `.htaccess` or `.user.ini` someone edited and to take out the files a
  newer release no longer has.

## An update

One step per request, driven by the administrator's page, so no request comes
near the host's time limit. The job is `data/updates/job.json`; only the page
that started it holds its token (sent in `X-Foliore-Update`), and another
administrator's page can take it over with `updates/resume`.

1. **download** the ZIP into a work folder on the same disk as the code
   (`data/updates/work-<id>`, or `.foliore-update-<random>` next to
   `index.php` when the data folder is on another disk).
2. **verify** its SHA-256 and every entry (all under `foliore-web/`, no `..`,
   no links, no `config.php`, no database, nothing in `data/` but its three
   protection files), and unpack it.
3. **backup**: from here the site answers "Updating" (503) to everyone else,
   so the copy is all there is. `data/updates/backups/<date>-<version>/` gets
   `code/`, `config.php`, `db/<key>.sqlite` (`VACUUM INTO`) and `blobs/<key>/`
   (hard links; none when the disk can't link). `backup.json` is written last.
4. **swap**: the old version writes the rescue script, loads every one of its
   classes, then renames `app/` and `assets/` out and the new ones in, and
   each other file over the old one. A failed rename puts back the ones done.
5. **migrate** (new version): every account's database is brought up to date,
   without waiting for its owner to sign in.
6. **check** (new version): the files say the new version, PHP runs it (a
   stale OPcache answers 503 `update_stale_code` and the page asks again), and
   every database passes `PRAGMA quick_check`.

If migrate or check fails, the update undoes itself in that same request: the
code and the databases of the copy come back. If the new version can't answer
at all, the page posts the update's token to `foliore-rescue-<random>.php`,
which needs nothing but itself: it copies the old code and databases back,
ends "Updating", writes `data/updates/rescued.json` and deletes itself.

The steps after the swap run on the new version: the job file must stay
readable by every later version.

## Going back

`updates/restore` takes a copy of the present first, then, in one request,
puts the copy's code back and, when a database's `user_version` differs from
the copy's, every database. Both happen or neither. No request of the version
going away opens a database in between: it would bring an older one up to its
own format.

The last three copies are kept, and the ones a job uses.
