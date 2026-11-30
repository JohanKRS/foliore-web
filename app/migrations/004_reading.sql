-- Foliore Web schema, version 4: reading positions and bookmarks, as the
-- app's records (ReadingState.kt). See app/src/Library/Reading.php.

-- One row per record: the position of a book, or one bookmark. A record only
-- replaces the stored one when it is newer (its clock, then its device), so a
-- page turned here and a position brought by the sync never undo each other.
CREATE TABLE reading_record (
  kind TEXT NOT NULL CHECK (kind IN ('position', 'bookmark')),
  id TEXT NOT NULL,
  book_id TEXT NOT NULL,
  record_json TEXT NOT NULL,
  PRIMARY KEY (kind, id)
);

CREATE INDEX reading_record_book ON reading_record (book_id);
