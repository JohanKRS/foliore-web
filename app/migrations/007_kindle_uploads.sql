-- Foliore Web schema, version 7: MOBI and AZW3 uploads. The browser converts
-- the book to EPUB and sends the EPUB followed by the Kindle file in one
-- upload: converted_size is where the EPUB ends. While a duplicate waits for
-- the person's choice, source_blob_id keeps the Kindle file next to blob_id.

ALTER TABLE upload ADD COLUMN converted_size INTEGER;
ALTER TABLE upload ADD COLUMN source_blob_id TEXT;
