-- Foliore Web schema, version 1.
-- The library tables mirror the Android app's SQLDelight schema
-- (shared/src/commonMain/sqldelight/com/foliore/shared/db/Library.sq) so a
-- synced book maps one to one. File paths are relative to the data folder.

CREATE TABLE settings (
  key TEXT NOT NULL PRIMARY KEY,
  value TEXT NOT NULL
);

CREATE TABLE sessions (
  id_hash TEXT NOT NULL PRIMARY KEY,
  csrf_token TEXT NOT NULL,
  created_at INTEGER NOT NULL,
  last_seen_at INTEGER NOT NULL,
  expires_at INTEGER NOT NULL,
  user_agent TEXT,
  ip TEXT
);
CREATE INDEX sessions_expires_at ON sessions(expires_at);

CREATE TABLE login_attempts (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  ip TEXT NOT NULL,
  attempted_at INTEGER NOT NULL,
  succeeded INTEGER NOT NULL
);
CREATE INDEX login_attempts_ip_time ON login_attempts(ip, attempted_at);
CREATE INDEX login_attempts_time ON login_attempts(attempted_at);

CREATE TABLE book (
  id TEXT NOT NULL PRIMARY KEY,
  original_file_path TEXT NOT NULL,
  prepared_file_path TEXT,
  cover_image_path TEXT,
  cover_thumb_path TEXT,
  original_hash_sha256 TEXT NOT NULL,
  file_size_bytes INTEGER NOT NULL,
  imported_at TEXT NOT NULL,
  updated_at TEXT NOT NULL,
  last_prepared_at TEXT,
  last_exported_at TEXT,
  last_synced_at TEXT,
  status TEXT NOT NULL,
  sync_status TEXT NOT NULL,
  revision INTEGER NOT NULL,
  updated_by_device_id TEXT NOT NULL,
  technical_status TEXT
);
CREATE INDEX book_original_hash ON book(original_hash_sha256);

CREATE TABLE book_metadata (
  book_id TEXT NOT NULL PRIMARY KEY REFERENCES book(id) ON DELETE CASCADE,
  title TEXT NOT NULL,
  subtitle TEXT,
  authors_json TEXT NOT NULL,
  sort_author TEXT,
  language TEXT,
  publisher TEXT,
  published_date TEXT,
  description TEXT,
  tags_json TEXT NOT NULL,
  isbn TEXT,
  identifiers_json TEXT NOT NULL,
  series_name TEXT,
  series_index REAL,
  source TEXT NOT NULL
);

CREATE TABLE epub_technical_info (
  book_id TEXT NOT NULL PRIMARY KEY REFERENCES book(id) ON DELETE CASCADE,
  epub_version TEXT,
  opf_path TEXT NOT NULL,
  nav_path TEXT,
  ncx_path TEXT,
  cover_href TEXT,
  package_identifier TEXT,
  has_nav INTEGER NOT NULL,
  has_ncx INTEGER NOT NULL,
  manifest_item_count INTEGER NOT NULL,
  spine_item_count INTEGER NOT NULL,
  warnings_json TEXT NOT NULL,
  errors_json TEXT NOT NULL
);
