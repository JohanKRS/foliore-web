-- Foliore Web schema, version 6: online metadata lookups. Catalog answers
-- (Open Library, Internet Archive, BnF) are kept for 15 minutes, like the
-- app's MetadataHttpClient cache, so opening a result or applying its cover
-- does not ask again. Errors are never kept. metadata_throttle spaces Open
-- Library requests across PHP requests (the app keeps this in memory).

CREATE TABLE metadata_cache (
  url TEXT PRIMARY KEY NOT NULL,
  body BLOB NOT NULL,
  expires_at INTEGER NOT NULL
);

CREATE TABLE metadata_throttle (
  host TEXT PRIMARY KEY NOT NULL,
  next_at REAL NOT NULL
);
