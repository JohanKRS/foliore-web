-- Foliore Web schema, version 14: the AI's research on each book (version 0.15.0).
--
-- What the AI found on the web about a book before drawing its covers: the
-- genre, setting, tone, motifs and the usual look of its covers. It is kept
-- so that more covers, another set or a cover drawn again start from it
-- without searching again, and it is asked again only when the book's
-- title, authors or series change (the fingerprint). It goes with the book.
CREATE TABLE ai_brief (
  book_id TEXT NOT NULL PRIMARY KEY REFERENCES book(id) ON DELETE CASCADE,
  fingerprint TEXT NOT NULL,
  brief TEXT NOT NULL,
  created_at TEXT NOT NULL
);
