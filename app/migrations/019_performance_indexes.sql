-- Foliore Web schema, version 19: indexes for library listing, blob garbage
-- collection, cover history, reading records, shares, background jobs, and AI
-- conversations.

-- Library shelf and trash queries filter on trashed_at.
CREATE INDEX IF NOT EXISTS book_trashed_imported ON book(trashed_at, imported_at);
CREATE INDEX IF NOT EXISTS book_trashed_only ON book(trashed_at) WHERE trashed_at IS NOT NULL;

-- Partial indexes so BlobStore::isReferenced() avoids full table scans.
CREATE INDEX IF NOT EXISTS book_original_file ON book(original_file_path) WHERE original_file_path IS NOT NULL;
CREATE INDEX IF NOT EXISTS book_prepared_file ON book(prepared_file_path) WHERE prepared_file_path IS NOT NULL;
CREATE INDEX IF NOT EXISTS book_cover_image ON book(cover_image_path) WHERE cover_image_path IS NOT NULL;
CREATE INDEX IF NOT EXISTS book_cover_thumb ON book(cover_thumb_path) WHERE cover_thumb_path IS NOT NULL;
CREATE INDEX IF NOT EXISTS book_original_blob ON book_original(blob_id);
CREATE INDEX IF NOT EXISTS upload_state_updated ON upload(state, updated_at);
CREATE INDEX IF NOT EXISTS upload_blob ON upload(blob_id) WHERE blob_id IS NOT NULL;
CREATE INDEX IF NOT EXISTS upload_source_blob ON upload(source_blob_id) WHERE source_blob_id IS NOT NULL;

-- Cover history lookups, listing, and blob GC.
CREATE INDEX IF NOT EXISTS cover_history_cover_blob ON cover_history(cover_blob);
CREATE INDEX IF NOT EXISTS cover_history_thumb_blob ON cover_history(thumb_blob);
CREATE INDEX IF NOT EXISTS cover_history_created ON cover_history(created_at DESC);

-- Single-book reading record queries and ordering.
CREATE INDEX IF NOT EXISTS reading_record_book_kind_id ON reading_record(book_id, kind, id);

-- Share expiration cleanup and book deletion cleanup.
CREATE INDEX IF NOT EXISTS share_expires_at ON share(expires_at);
CREATE INDEX IF NOT EXISTS share_item_book_id ON share_item(book_id);

-- Background job cleanup on finished_at.
CREATE INDEX IF NOT EXISTS background_job_finished_at ON background_job(finished_at) WHERE finished_at IS NOT NULL;

-- AI conversation status filtering (working/idle) and trimming.
CREATE INDEX IF NOT EXISTS ai_conversation_status_updated ON ai_conversation(status, updated_at);
