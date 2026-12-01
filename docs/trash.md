# Trash

Deleting a book moves it to the Trash. From the Trash it can be restored or
deleted permanently, and a book left there for 30 days is deleted permanently
by itself. Each account has its own Trash.

## Moving to the Trash and restoring

The Trash is a state of the book, not an edit. Moving a book to the Trash sets
its `trashed_at` (`trashedAt` in the API) to the current time, as an ISO-8601
UTC timestamp, and restoring it clears it. Neither changes the book's revision,
`updatedAt` or files. A trashed book keeps its files, reading position and
bookmarks, and is not shown, read, edited, sent or exported until it is
restored.

## Deleting permanently

- "Delete permanently" and "Empty Trash" delete the book, its files, its
  positions and its bookmarks from this server.
- A book whose `trashedAt` is 30 days old or more is deleted permanently when
  the library or the Trash is listed. A `trashedAt` that is not a valid
  timestamp is never old enough: the book stays in the Trash until someone
  restores it or deletes it.
- The Trash lists books most recently moved first, comparing `trashedAt` by
  instant in whole milliseconds and then as text.

## Importing

Duplicate checks skip trashed books. Importing a file that matches a trashed
book adds a new book, and the trashed one stays in the Trash.

## Before 0.8.0

Versions 0.3.0 to 0.7.0 synced the Trash with the Foliore app through Google
Drive (sync format v5, described in the app's docs/SYNC_SPEC.md). Foliore Web
no longer syncs; the Trash works the same way on the server.
