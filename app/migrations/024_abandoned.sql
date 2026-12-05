-- Foliore Web schema, version 24: books started and abandoned.
--
-- abandoned_at is when the person marked the book abandoned: it is then
-- neither read nor being read, and keeps its place and how far it was read.
-- Reading on in it (its place moving on) takes the mark away.
--
-- Marking a book read by hand makes its progress the whole book. stopped_at
-- keeps how far it had been read, so that a book marked abandoned right after
-- (the library's mark goes from read to abandoned) still tells where its
-- reading stopped.
ALTER TABLE reading_progress ADD COLUMN abandoned_at INTEGER;
ALTER TABLE reading_progress ADD COLUMN stopped_at REAL;
