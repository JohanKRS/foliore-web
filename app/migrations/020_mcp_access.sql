-- Foliore Web schema, version 20: an assistant's access (MCP, see
-- app/src/Mcp) is a session of its own kind. Its token is shown once and
-- only its SHA-256 is kept, like a browser's cookie; it never signs in a
-- browser, and it lasts until it is revoked.

ALTER TABLE sessions ADD COLUMN kind TEXT NOT NULL DEFAULT 'browser';
CREATE INDEX sessions_user_kind ON sessions(user_id, kind);
