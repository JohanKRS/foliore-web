-- Foliore Web schema, version 16: what the AI tells the reader of its research (version 0.15.0).
--
-- With its research on a book, the AI writes a sentence or two about it for
-- the reader, in the language of the page they asked from, which the
-- conversation beside the covers starts with. It is kept with the research,
-- with its language: a page in another language gets the research without it.
ALTER TABLE ai_brief ADD COLUMN summary TEXT NOT NULL DEFAULT '';
ALTER TABLE ai_brief ADD COLUMN summary_language TEXT NOT NULL DEFAULT '';
