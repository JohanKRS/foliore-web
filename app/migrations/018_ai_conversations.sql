-- Foliore Web schema, version 17: the conversations with the AI (version 0.16.0).
--
-- What the person asked the AI beside a book's covers or details, beside the
-- covers or details of several books, or in the reader, with what the AI
-- answered and drew, and the work still to do. The work runs on the server,
-- in processes of its own (ai_runner), so the page can be closed and opened
-- again, or the site left, while the AI goes on. Each conversation is sealed
-- with the library's public key, like the covers the AI draws: the server
-- writes it with no key, and only a signed-in session opens it. The columns
-- left readable say only what kind of work it is, for which books, and how
-- far it has come, for the list and the progress shown in the header.
CREATE TABLE ai_conversation (
  id TEXT NOT NULL PRIMARY KEY,
  kind TEXT NOT NULL,
  book_ids TEXT NOT NULL,
  status TEXT NOT NULL,
  progress TEXT NOT NULL DEFAULT '{}',
  state TEXT NOT NULL,
  summary TEXT NOT NULL DEFAULT '',
  created_at INTEGER NOT NULL,
  updated_at INTEGER NOT NULL,
  seen_at INTEGER NOT NULL DEFAULT 0
);
CREATE INDEX ai_conversation_updated ON ai_conversation(updated_at);
CREATE INDEX ai_conversation_books ON ai_conversation(kind, book_ids);

-- The processes doing a conversation's work: each beats while it works, so a
-- process the server stopped is seen, and its work is taken up again.
CREATE TABLE ai_runner (
  id TEXT NOT NULL PRIMARY KEY,
  conversation_id TEXT NOT NULL REFERENCES ai_conversation(id) ON DELETE CASCADE,
  pid INTEGER,
  beat_at INTEGER NOT NULL
);
CREATE INDEX ai_runner_conversation ON ai_runner(conversation_id);
