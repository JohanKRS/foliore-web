-- Foliore Web schema, version 21: the person's rating of each book, 1 to 5
-- stars. A book without a row has no rating. It belongs to the book, not to
-- its file: replacing the file keeps it; the Trash keeps it; deleting the
-- book for good takes it away. rated_at is when it was last given, in epoch
-- milliseconds.

CREATE TABLE book_rating (
  book_id TEXT PRIMARY KEY NOT NULL,
  rating INTEGER NOT NULL CHECK (rating BETWEEN 1 AND 5),
  rated_at INTEGER NOT NULL
);
