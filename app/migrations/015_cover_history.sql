-- Foliore Web schema, version 15: the covers each book has had and could have (version 0.15.0).
--
-- Every cover a book gets (the one its EPUB came with, one sent from the
-- computer or found in a catalog, one the AI drew or improved) is kept here,
-- with its thumbnail, as encrypted blobs like the book's own cover. Covers the
-- AI draws are kept as soon as they are drawn, also the ones not used, so the
-- person can come back to them. The book's cover is one of these, sharing its
-- blobs; a book deleted for good takes its covers with it.
CREATE TABLE cover_history (
  id TEXT NOT NULL PRIMARY KEY,
  book_id TEXT NOT NULL REFERENCES book(id) ON DELETE CASCADE,
  source TEXT NOT NULL,
  cover_blob TEXT NOT NULL,
  thumb_blob TEXT NOT NULL,
  width INTEGER NOT NULL,
  height INTEGER NOT NULL,
  created_at TEXT NOT NULL,
  details TEXT NOT NULL DEFAULT '{}'
);
CREATE INDEX cover_history_book ON cover_history(book_id, created_at);

-- The covers the books have now, as the first of their history (their size
-- is read when they are first shown). Where a book has never been given
-- another cover, it is the EPUB's own.
INSERT INTO cover_history (id, book_id, source, cover_blob, thumb_blob, width, height, created_at, details)
SELECT lower(hex(randomblob(16))), b.id,
  CASE WHEN EXISTS (SELECT 1 FROM book_change c WHERE c.book_id = b.id AND c.line LIKE '%"type":"cover\_updated"%' ESCAPE '\') THEN 'library' ELSE 'original' END,
  b.cover_image_path, b.cover_thumb_path, 0, 0, b.updated_at, '{}'
FROM book b WHERE b.cover_image_path IS NOT NULL AND b.cover_thumb_path IS NOT NULL;
