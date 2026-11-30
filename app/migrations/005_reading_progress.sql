-- Foliore Web schema, version 5: how far each book was read on this server,
-- for the library's progress bars and "Recently read" order. Like the app's
-- local progress (ReadingStateRepository.progress), it is not synced: the
-- position records in reading_record are.

CREATE TABLE reading_progress (
  book_id TEXT PRIMARY KEY NOT NULL,
  content_hash TEXT NOT NULL,
  fraction REAL NOT NULL,
  read_at INTEGER NOT NULL
);
