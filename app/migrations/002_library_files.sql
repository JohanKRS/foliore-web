-- Foliore Web schema, version 2: book files.
--
-- Every book file (original EPUB, prepared EPUB, cover, thumbnail) is an
-- encrypted blob in data/blobs, named by a random id. The *_path columns of
-- book hold those blob ids instead of file paths. See app/src/Storage/BlobStore.php
-- and app/src/Security/Vault.php.

-- The library key, sealed for this session (see Vault::sealForSession).
ALTER TABLE sessions ADD COLUMN vault_key TEXT;

-- Hash of the readable content, ignoring metadata and cover, used to spot the
-- same book imported again with different metadata. Same as the app's
-- .content-fingerprint-v1 file.
ALTER TABLE book ADD COLUMN content_fingerprint TEXT;
CREATE INDEX book_content_fingerprint ON book(content_fingerprint);

CREATE TABLE blob (
  id TEXT NOT NULL PRIMARY KEY,
  sha256 TEXT NOT NULL,
  size INTEGER NOT NULL,
  created_at INTEGER NOT NULL
);

-- Files as they were imported, kept apart from the EPUB that edits and sync
-- replace (the app's originals/<book>/index.json).
CREATE TABLE book_original (
  id TEXT NOT NULL PRIMARY KEY,
  book_id TEXT NOT NULL REFERENCES book(id) ON DELETE CASCADE,
  name TEXT NOT NULL,
  format TEXT NOT NULL,
  blob_id TEXT NOT NULL,
  size INTEGER NOT NULL,
  created_at TEXT NOT NULL
);
CREATE INDEX book_original_book ON book_original(book_id);

-- The lines of the book's changes.jsonl, in order.
CREATE TABLE book_change (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  book_id TEXT NOT NULL REFERENCES book(id) ON DELETE CASCADE,
  line TEXT NOT NULL
);
CREATE INDEX book_change_book ON book_change(book_id);

-- Files being uploaded in parts, and imports waiting for a duplicate review.
CREATE TABLE upload (
  id TEXT NOT NULL PRIMARY KEY,
  name TEXT NOT NULL,
  size INTEGER NOT NULL,
  received INTEGER NOT NULL,
  parts INTEGER NOT NULL,
  state TEXT NOT NULL,
  blob_id TEXT,
  review_json TEXT,
  created_at INTEGER NOT NULL,
  updated_at INTEGER NOT NULL
);
