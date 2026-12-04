-- Foliore Web schema, version 23: when the reading of a book read ended.
--
-- finished_at is when a book became read: the reader reached its end, or the
-- person marked it read. A book marked read that was read elsewhere, or long
-- ago, was not read that day, and the statistics counted it so. read_on is
-- when the reading ended, as far as is known: when the reader reached the end
-- of a book read here, or when a book being read here was marked read. It is
-- null for a book read at no known date, which still counts as read.
ALTER TABLE reading_progress ADD COLUMN read_on INTEGER;

-- The books read to their end in the reader were finished then: read_at took
-- the same time, and only moves on from there. The ones marked read by hand
-- before this, read_at older than finished_at, are left at no known date,
-- unless they were being read here in the hour before.
UPDATE reading_progress SET read_on = finished_at
  WHERE finished_at IS NOT NULL AND read_at > 0 AND finished_at - read_at <= 3600000;
