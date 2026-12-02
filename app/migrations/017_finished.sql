-- Foliore Web schema, version 17: books marked as read (version 0.16.0).
--
-- A book is read when the reader reaches its end, or when the person marks it
-- so, alone or with others chosen in the library. finished_at is when; "not
-- read" takes the book's progress and place away, so it opens from the start.
-- A book marked read without having been opened here has read_at 0: marking
-- it does not make it one of the books read recently.
ALTER TABLE reading_progress ADD COLUMN finished_at INTEGER;
