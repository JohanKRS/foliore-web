-- Foliore Web schema, version 22: time spent reading, for the statistics page.
--
-- The reader counts the time a book is read (its page in view, the last page
-- turned a few minutes ago at most) and sends it with the position. It is kept
-- by hour, in epoch hours (UTC), so that the page lays it out by day in the
-- browser's own time zone. Hours are the person's reading: a book deleted for
-- good leaves them, and marking a book not read keeps them.
CREATE TABLE reading_time (
  hour INTEGER NOT NULL,
  book_id TEXT NOT NULL,
  seconds INTEGER NOT NULL,
  PRIMARY KEY (hour, book_id)
);
