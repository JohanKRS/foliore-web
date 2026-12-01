-- Foliore Web schema, version 12: share links (version 0.9.0).
--
-- A link that lets whoever has it download one or more books for a few days,
-- without signing in. Making one copies each book's EPUB (and its cover) to
-- data/shares/<id>/, locked with a key that only the link carries: the server
-- keeps the key's fingerprint as the id, and cannot open the copies without
-- the link. Titles and authors stay readable, as they are in the library.
--
-- The links are kept in the main database, next to the accounts, because
-- opening one has no account to go by. Libraries in the users folders run the
-- same migrations, and their tables simply stay empty.
CREATE TABLE share (
  id TEXT NOT NULL PRIMARY KEY,
  user_id TEXT NOT NULL REFERENCES users(id) ON DELETE CASCADE,
  created_at INTEGER NOT NULL,
  expires_at INTEGER NOT NULL
);
CREATE INDEX share_user_id ON share(user_id);

CREATE TABLE share_item (
  share_id TEXT NOT NULL REFERENCES share(id) ON DELETE CASCADE,
  position INTEGER NOT NULL,
  book_id TEXT NOT NULL,
  title TEXT NOT NULL,
  authors TEXT NOT NULL,
  file_name TEXT NOT NULL,
  size INTEGER NOT NULL,
  has_cover INTEGER NOT NULL,
  PRIMARY KEY (share_id, position)
);
