-- Foliore Web schema, version 3: library sync (format v4, the app's).
-- See app/src/Sync/SyncEngine.php.

-- Books deleted here that the synced library must also delete, by library
-- ("drive:<account>"). A deletion is final on every device (the app's
-- PendingRemoteDeletionStore).
CREATE TABLE sync_deletion (
  scope TEXT NOT NULL,
  book_id TEXT NOT NULL,
  PRIMARY KEY (scope, book_id)
);

-- Each book's entry in the synced index as of the last finished sync: the
-- common base when the book was edited here and elsewhere (the app's local
-- manifest cache).
CREATE TABLE sync_base (
  scope TEXT NOT NULL,
  book_id TEXT NOT NULL,
  entry_json TEXT NOT NULL,
  PRIMARY KEY (scope, book_id)
);

-- Index records already downloaded. They never change once written.
CREATE TABLE sync_record_cache (
  key TEXT NOT NULL PRIMARY KEY,
  text TEXT NOT NULL
);

-- The sync in progress. It runs in short steps, one request each, so a host's
-- time limit never cuts it off; a lease keeps two steps from running at once.
CREATE TABLE sync_run (
  id INTEGER NOT NULL PRIMARY KEY CHECK (id = 1),
  run_id TEXT NOT NULL,
  scope TEXT NOT NULL,
  started_at INTEGER NOT NULL,
  lease_until INTEGER NOT NULL,
  state_json TEXT NOT NULL
);
