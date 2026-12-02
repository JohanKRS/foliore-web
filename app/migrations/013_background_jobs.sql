-- Foliore Web schema, version 13: requests that run in the background (version 0.14.0).
--
-- An AI request can take minutes, and some hosts stop the web server's PHP
-- processes long before that, whatever max_execution_time says (LiteSpeed on
-- Hostinger, at 120 seconds). Such a request is answered at once with a job;
-- the work runs in a command line PHP process of its own (or after the answer,
-- in the same process), and the page asks for its result. What was asked and
-- what came back are encrypted with a key that only the browser's session
-- cookie opens. A job is kept for an hour.
--
-- The jobs are kept in the main database, next to the sessions they belong to.
-- Libraries in the users folders run the same migrations, and the table simply
-- stays empty.
CREATE TABLE background_job (
  id TEXT NOT NULL PRIMARY KEY,
  session_hash TEXT NOT NULL,
  route TEXT NOT NULL,
  request TEXT NOT NULL,
  state TEXT NOT NULL,
  runner TEXT,
  pid INTEGER,
  note TEXT,
  answer TEXT,
  created_at INTEGER NOT NULL,
  beat_at INTEGER,
  finished_at INTEGER
);
CREATE INDEX background_job_created_at ON background_job(created_at);
