-- Foliore Web schema, version 11: account photos (version 0.9.0).
--
-- A photo an account chose for itself, shown in its menu and, to
-- administrators, in Settings > Accounts. It is a small JPEG kept next to the
-- account in the main database. Like the account's name it is not part of the
-- library, so it is not encrypted with the library's key. Libraries in the
-- users folders run the same migrations, and their table simply stays empty.
CREATE TABLE user_avatars (
  user_id TEXT NOT NULL PRIMARY KEY REFERENCES users(id) ON DELETE CASCADE,
  image BLOB NOT NULL,
  updated_at INTEGER NOT NULL
);
