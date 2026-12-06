# Updates

Settings › Updates updates Foliore Web in place from the repository's GitHub
releases, keeps a copy before each update, and goes back to one. The code is
in `app/src/Update/`; the routes are in `Api/UpdatesController.php`.

## Releases

- The list comes from `releases.json`, an asset of every release, read at
  `github.com/JohanKRS/foliore-web/releases/latest/download/releases.json`:
  an ordinary download, with no limit on how often it is asked. The release
  workflow writes it with `tools/releases-json.php` before publishing: the
  published releases tagged `vX.Y.Z` (drafts, pre-releases and other tags,
  such as `dictionaries`, are left out) in the shape of GitHub's API, with
  only the fields the updater reads, plus the release being made, its
  SHA-256 taken from the ZIPs just built. `gh release create` publishes the
  release only once its files are all up, so the latest release always has
  it. The list is kept in the main database's settings. GitHub is asked when
  an administrator checks, and by the daily check (`POST updates/daily`,
  which the page sends in the background when `state.updateCheckDue` says
  so; a failed daily check waits an hour).
- When the latest release has no `releases.json` (made before it existed,
  or by hand), or the file can't be fetched or read, the list comes from
  `api.github.com/repos/JohanKRS/foliore-web/releases`, as before. Without a
  token GitHub's API allows 60 requests an hour per address, which a shared
  host shares with every other site on it; versions up to 0.35.0 only ask
  the API, so they reach the first version with `releases.json` through it.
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
   (hard links; none when the disk can't link or the host turns `link()` off,
   as some shared hosting does: going back then copies the files). `backup.json`
   is written last. Functions a host may turn off (`link`, `set_time_limit`,
   `ignore_user_abort`, `disk_free_space`, `posix_geteuid`, `tempnam`) are
   checked with `function_exists` first; CI runs the update tests without them.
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

### Pages open during an update

The page that ran the update loads itself again once the job is done (the
address is changed with `history.replaceState`, not as a move to another
screen: in the installed app that move would cancel the reload). Every other
page that was open, on any device, still runs the old scripts, and in the
installed app it can stay open for days. It changes over by itself at its
next move to another screen, which then loads the page again on that screen
(`assets/js/version.js`):

- every JSON answer carries `X-Foliore-Version`, and the page has its own in
  `data-version`;
- a service worker of other files says so as it takes over (a `message` with
  its stamp), for the files changed without a new version;
- a screen's script that cannot load loads the page again, once.

Every module the page loads carries the asset stamp: the import map comes
before the module preloads, since a browser resolves the imports of a
preloaded module as it parses it, and an import map that comes after them
leaves those without the stamp, where an old copy kept by the previous
service worker answers for them.

## Going back

`updates/restore` takes a copy of the present first, then, in one request,
puts the copy's code back and, when a database's `user_version` differs from
the copy's, every database. Both happen or neither. No request of the version
going away opens a database in between: it would bring an older one up to its
own format.

The last three copies are kept, and the ones a job uses.

## Checking and fixing the installation

`Inspection` compares the folder with `app/release.json` and with what
Foliore itself writes, and returns findings, each with a kind, a path, a
severity (danger, warning, info), a fix (reinstall, original, quarantine,
permissions) and whether it comes ticked:

- **The release's files**: `missing`, `changed` (a changed script is a
  danger), `extra` (in `app/` or `assets/` but not in the release), and
  `edited` for `.htaccess` and `.user.ini`, which updates keep.
- **Next to `index.php`**: `script`, `library` (books or a `foliore.sqlite`
  anyone could download), `archive` (ZIPs, dumps, backups), `copy` (another
  Foliore that was never installed) or `site` (one with its own `config.php`),
  `misplaced` (files with the SHA-256 of a release file, or a folder mostly
  made of them), `unused` (the Docker or source package's files), `symlink`
  and `foreign`. What hosts put there themselves (`.well-known`, `cgi-bin`) is
  left out.
- **In the data folder**: scripts and web server rules (`rules`) anywhere but
  the data folder's own protection files, and `foreign` for what Foliore
  doesn't keep there. `updates/` (copies of the code, the quarantine) is not
  walked.
- **Permissions**: files and folders anyone may write, only where PHP owns
  them: where it doesn't, that permission may be what lets PHP write at all.

The result is kept in `data/updates/inspection.json`; the page checks again
when the version changed or the result is a day old, and when asked.

### The server's PHP

Hosts change PHP after Foliore is installed: choosing another PHP version in
the control panel often brings that version's own list of extensions. On
Hostinger, moving to PHP 8.4 turned `sodium` off, and every book file, large
cover, download and the OpenAI key stopped opening with "Something went
wrong". `Install\PhpEnvironment` covers that:

- **Installation** shows PHP's version and the installer's checks again (the
  extensions Foliore needs and the ones it uses, SQLite, `post_max_size`,
  `memory_limit`, `max_execution_time`), plus the command line PHP that runs
  AI requests in the background (`Background\Spawn`: why it can't start, or
  why it last failed). What is fine folds under "Show every check".
- **What changed**: PHP's version and which of those extensions are on are
  kept in the installation's settings (`php.environment`). When they differ,
  the change (from, to, turned off, turned on) is noted with its time and
  shows in Installation for 30 days. Several changes before an administrator
  looks count as one.
- **Banners**: everyone sees a danger banner (and the sign-in page a notice)
  while an extension Foliore needs is off (`state.phpMissing`).
  Administrators see a warning while one Foliore uses was turned off by a
  change (`state.phpTurnedOff`), until one of them opens Settings › Updates.
- **Errors**: an unexpected error whose function, class or constant belongs
  to an extension that is off, or any while one Foliore needs is off, answers
  503 `php_extension_missing` with the extensions (a page: the same, in
  English) instead of 500 `server_error`. Kindle's per-book errors do too.
- **Updates** don't start while an extension Foliore needs is off
  (`ready.missing`).

`updates/repair` takes the ids of the ticked findings, looks at the folder
again and keeps only what it finds now (a path never comes from the page). It
is a job like an update's: `download` and `verify` (the running version, only
when release files need putting back), `backup`, `swap`, `check`. In `swap`,
in one request, what was ticked moves to `data/updates/quarantine/<id>/`
(the item and an `entry.json` saying where it came from), then the release's
`app/` and `assets/` come back whole (their extras go to the quarantine first,
not away) and its other files one by one, then the write permission is taken
away. If a move fails, the moves are put back. If `check` fails, it is undone
like an update.
