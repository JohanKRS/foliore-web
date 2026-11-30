-- Foliore Web schema, version 8: the Trash (sync format v5, docs/trash.md).
--
-- When the book went to the Trash, as an ISO-8601 UTC timestamp; NULL while
-- it is in the library. It is a state of the book next to its content: moving
-- to the Trash or restoring changes neither the revision nor the sync status.
ALTER TABLE book ADD COLUMN trashed_at TEXT;
