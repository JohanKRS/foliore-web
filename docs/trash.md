# Trash (sync format v5)

Deleting a book moves it to the Trash on every device. From the Trash it can be
restored or deleted permanently, and a book left there for 30 days is deleted
permanently by itself. The Foliore app and Foliore Web implement this the same
way. It builds on the v4 index of the app's
[docs/SYNC_SPEC.md](https://github.com/JohanKRS/foliore/blob/main/docs/SYNC_SPEC.md);
whatever this page does not mention is unchanged.

## The index

- A book entry (`ManifestBookSnapshot`) gains an optional `trashedAt`: when the
  book went to the Trash, as an ISO-8601 UTC timestamp like `updatedAt`.
  Missing or null means the book is in the library. Entries are encoded with
  `encodeDefaults` off, so a book in the library has no `trashedAt` at all.
- A trashed book is a live entry. Its files, reading position and bookmarks
  stay, and collection keeps them like any live book's. Only a permanent
  deletion writes the v4 tombstone (`deleted: true`), which stays final.
- A v5 client publishes indexes with `schemaVersion: 5`, in journal records with
  `schema: 2`. It reads records with `schema` 1 and 2 and indexes with
  `schemaVersion` 4 and 5, and its first sync with a v4 library publishes a
  record, which upgrades it.
- A v4 client stops at any record with `schema` above 1 ("Unsupported library
  version"). So it never shows a trashed book as a library book, and never
  publishes it again without its `trashedAt`. Once one device syncs with v5,
  the others need a v5 version to keep syncing.

## Moving to the Trash and restoring

The Trash is a state of the book, not an edit. Moving a book to the Trash sets
`trashedAt` to the current time, and restoring it clears it. Neither changes the
book's revision, `updatedAt`, `updatedByDeviceId`, sync status or files. So
nothing is uploaded or downloaded again, and an edit made at the same time on
another device is not a conflict. A trashed book is not shown, read, edited,
sent or exported until it is restored.

## Syncing a device with the index

Each device keeps each book's index entry as of its last finished sync (the
app's local manifest cache, the web's `sync_base`). When a book is both in the
local library and in the index, its Trash state comes from three values: the
base `B`, the local value `L` and the index's value `R`.

| Case | Result |
| --- | --- |
| `L` = `R` | Nothing to do. |
| `L` = `B` | Only the index changed: take `R`. |
| `R` = `B` | Only this device changed: keep `L` and publish it. |
| Both changed, or no base | In the Trash if either side has it there, with the later time. |

A book only in the index arrives with its `trashedAt`. Trashed books are
downloaded too, so they can be restored on any device. A book only on this
device is published with its own value.

The state is decided before downloading and applied after the downloads, so a
download of newer content keeps it. A sync that only changes Trash states
publishes a record without uploading any file.

## Concurrent records

When the journal has more than one live version of a book (records from
devices that had not seen each other):

1. A tombstone wins over everything, the Trash included.
2. Otherwise the result is in the Trash if any version is, with the latest
   `trashedAt`. A restore can't be concurrent with the move it undoes, because
   it is made on top of the trashed version.
3. The versions are compared without `trashedAt` and merged as in v4: identical
   versions count once, independent metadata edits merge, and incompatible
   edits keep a recovered-conflict copy. Every resulting entry, copies
   included, gets the Trash state of step 2.

The latest `trashedAt` is the one with the latest instant, compared in whole
milliseconds; between equal instants, the larger text wins. A `trashedAt` that
is not a valid timestamp counts as 1970-01-01T00:00:00Z when compared, and is
never old enough to be deleted permanently: the book stays in the Trash until
someone restores it or deletes it.

## Deleting permanently

- "Delete permanently" and "Empty Trash" delete as v4 does: the deletion
  intent is stored, the local copy goes, and the next sync publishes the
  tombstones.
- A book whose `trashedAt` is 30 days old or more is deleted permanently. With
  sync set up, this only happens during a sync, after the Trash states were
  decided against the index, so a restore made on another device in the
  meantime counts; the tombstones go out in the same record. A device that
  can't sync keeps those books in its Trash. Without sync, it happens when the
  library is loaded.

## Importing

Duplicate checks skip trashed books. Importing a file that matches a trashed
book adds a new book, and the trashed one stays in the Trash.
