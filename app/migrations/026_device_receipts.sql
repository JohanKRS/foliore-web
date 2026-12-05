-- Receipts live in the account's database. Replaying a report returns its original answer.
CREATE TABLE reading_report (
  book_id TEXT NOT NULL,
  report_id TEXT NOT NULL,
  saved INTEGER NOT NULL,
  clock INTEGER,
  PRIMARY KEY (book_id, report_id)
) WITHOUT ROWID;

-- Only an explicit sign-out authorizes a device to remove its offline copy.
CREATE TABLE revoked_device (
  id_hash TEXT PRIMARY KEY NOT NULL,
  user_id TEXT NOT NULL REFERENCES users(id) ON DELETE CASCADE
) WITHOUT ROWID;
