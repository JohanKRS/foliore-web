# Reading channel (addition to sync format v4)

Reading positions and bookmarks travel inside the library index
(`readingState` in each commit's manifest), so they only move with a full
sync. The reading channel is a light path next to it: each device keeps one
small file with its reading state in the library's root, writes it when the
person leaves a book or the app, and reads the other devices' files when a
book or the library opens. One write is a single small upload with no lock,
journal or commit, because each device only ever writes its own file.

The channel is an addition: the index keeps carrying `readingState` exactly as
before, so versions that do not know the channel keep working. Both the
Foliore app and Foliore Web implement it the same way.

## The file

- Name: `foliore-reading-<deviceId>.json`, in the root of the synced library
  (the Drive `appDataFolder` root, or the library folder for folder sync).
  `<deviceId>` is the device id the sync already uses (`android-<uuid>`,
  `web-<uuid>`), so it matches `[A-Za-z0-9_-]{1,128}`.
- The name does not start with `foliore-v4-`, so the index's own checks
  (duplicate names, journal clean-up) never look at it.
- Content: UTF-8 JSON, at most 2 MiB (readers ignore larger files):

```json
{
  "format": "foliore-reading",
  "version": 1,
  "libraryId": "<the index's libraryId>",
  "deviceId": "android-0b0c…",
  "deviceName": "Pixel 8",
  "updatedAt": 1764528000000,
  "positions": [ { "bookId": "…", "contentHash": "…", "locator": { "href": "…", "progression": 0.42, "textOffset": 1830, "quote": "…" }, "clock": 1764527990000, "deviceId": "android-0b0c…" } ],
  "bookmarks": [ { "id": "…", "bookId": "…", "contentHash": "…", "locator": { … }, "title": "…", "clock": 1764527000000, "deviceId": "…", "deleted": false } ]
}
```

- `positions` and `bookmarks` are the records of `ReadingState.kt`, encoded
  with every field (as in the index with defaults on). They hold the
  device's whole reading state for the books in its library, not only the
  records it created: whatever a device has learned travels on, even if the
  device that wrote it never comes back.
- `deviceName` is optional (at most 80 characters; left out when the device
  has none) and only used to tell the person where a position came from. The
  app uses the phone's name (`Settings.Global.DEVICE_NAME`), the web
  "Foliore Web". Readers do not require the file's `deviceId` to match its
  name. `updatedAt` is milliseconds since the
  epoch.
- Readers validate and merge the records with `ReadingState.merge` (newest
  `clock`, then `deviceId`, then `deleted`, then the record text) and drop
  what does not validate. A file that does not parse, has another `format`, a
  higher `version`, or a `libraryId` different from the index's (when the
  reader knows it) is ignored.

## Writing (push)

When: the person leaves a book (reader closed, app or tab sent to the
background) and the reading state changed since the last push. A device may
also push while reading, at most every 5 minutes. The app runs the push as
WorkManager work, so it finishes after the app closes; the web asks its server
with a `keepalive` request, and the server finishes the upload even if the
tab closes.

1. List the library root.
2. Stop unless the root holds a library: at least one `foliore-v4-commit-*`
   entry and, when `library.deleted.json` is there, at least one commit
   modified after the marker. Deleting the library writes a new marker and
   removes everything else, so after a deletion no commit is newer; recreating
   it keeps the marker and writes new commits, which are.
3. If `foliore-reading-<own id>.json` exists, replace its content in place
   (Drive: `PATCH /upload/drive/v3/files/<id>?uploadType=media`). Otherwise
   create it. Two pushes from the same device never run at the same time, so
   the name is never created twice; if a listing ever shows it twice, keep
   the most recently modified one and delete the others.

A device only pushes after it finished at least one full sync with this
library, so it knows the `libraryId`.

## Reading (pull)

When: a book opens, the library opens, the app or tab comes back to the
foreground. Before a full sync publishes the index, the device may pull too,
so the index carries the newest positions.

1. List the library root. Stop unless it holds a library (as for writing),
   and keep the `foliore-reading-*.json` files other than the device's own.
2. Download only the files whose `modifiedTime` (or Drive `version`) changed
   since the device last read them, and merge their records into the local
   reading state.

## Opening a book

The book opens at once at the local position; the pull runs alongside it with
a short time limit (about 3 seconds). If the pull brings a newer position for
this book (same `contentHash`, higher in the merge order, from another device)
that differs from where the person is, the reader offers it instead of
jumping: "Continue where you stopped on Pixel 8? (Chapter 5, 32%)", with
Continue and Stay. Turning a page answers Stay.

## The full sync

Nothing changes in the index: a full sync merges the local reading state (now
including what the channel brought) into `readingState` as before.

The removal guard ignores `foliore-reading-*.json` files when it decides
whether the store still holds a library (a lone reading file is not a
library). Deleting the library deletes every file in the store, these too.
Versions without the channel see the files as unknown root files: they never
read, rename or delete them, and only count them when nothing else is left.
