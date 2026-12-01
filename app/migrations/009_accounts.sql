-- Foliore Web schema, version 9: accounts (docs/accounts.md).
--
-- The main database (data/foliore.sqlite) lists the accounts and their
-- sessions. Each account has a library of its own: the first account keeps the
-- one already in the main database (library_dir ''), and every account made
-- later gets a folder users/<id> in the data folder with its own database and
-- files, locked with its own password. Libraries in those folders run the same
-- migrations; their users table simply stays empty.
--
-- password_state: 'set' (chosen by the person), 'new' (an administrator chose
-- it; the person picks their own at the first sign-in) or 'reset' (an
-- administrator replaced a forgotten one; the library opens again with the
-- account's recovery key, or starts over empty).
CREATE TABLE users (
  id TEXT NOT NULL PRIMARY KEY,
  username TEXT NOT NULL COLLATE NOCASE UNIQUE,
  role TEXT NOT NULL,
  library_dir TEXT NOT NULL,
  password_hash TEXT NOT NULL,
  password_state TEXT NOT NULL,
  created_at INTEGER NOT NULL,
  last_sign_in_at INTEGER
);

ALTER TABLE sessions ADD COLUMN user_id TEXT REFERENCES users(id) ON DELETE CASCADE;
CREATE INDEX sessions_user_id ON sessions(user_id);

-- An installation from before accounts: its password becomes the
-- administrator "admin", which keeps the library and the browsers signed in.
INSERT INTO users (id, username, role, library_dir, password_hash, password_state, created_at)
SELECT lower(hex(randomblob(16))), 'admin', 'admin', '', value, 'set', CAST(strftime('%s', 'now') AS INTEGER)
FROM settings WHERE key = 'password_hash';
UPDATE sessions SET user_id = (SELECT id FROM users WHERE library_dir = '');
DELETE FROM settings WHERE key = 'password_hash';
