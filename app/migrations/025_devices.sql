-- Foliore Web schema, version 25: reading devices (Foliore for Kindle).
--
-- A device signed in to an account is a session of its own kind ('device'),
-- with the name it gave (name). Like an assistant's access it lasts until it
-- is signed out in Settings › Devices, and only its SHA-256 is kept.
--
-- device_code is the short code Settings shows for a device to sign in with,
-- one per account at most. The code itself is not kept: code_hash is its
-- HMAC with the key in config.php, and vault_key is the library key sealed
-- with another HMAC of it, so the database alone does not give either away.
-- failures counts wrong codes typed anywhere while it is valid: after a few,
-- it stops working and Settings makes another.
ALTER TABLE sessions ADD COLUMN name TEXT;

CREATE TABLE device_code (
  user_id TEXT NOT NULL PRIMARY KEY REFERENCES users(id) ON DELETE CASCADE,
  code_hash TEXT NOT NULL UNIQUE,
  vault_key TEXT NOT NULL,
  created_at INTEGER NOT NULL,
  expires_at INTEGER NOT NULL,
  failures INTEGER NOT NULL DEFAULT 0
);
