-- Foliore Web schema, version 10: no Google Drive sync (version 0.8.0).
--
-- The library lives only on this server. What the sync kept is dropped: the
-- state of the synced library, the deletions it still had to send, the Google
-- sign-in, the settings passphrase and the reading channel's bookkeeping. The
-- books, their files, positions, bookmarks and settings stay as they are. The
-- copy in Google Drive is not touched.

DROP TABLE IF EXISTS sync_run;
DROP TABLE IF EXISTS sync_record_cache;
DROP TABLE IF EXISTS sync_base;
DROP TABLE IF EXISTS sync_deletion;

DELETE FROM settings WHERE key LIKE 'sync.%' OR key LIKE 'settings.sync.%' OR key LIKE 'reading.channel.%';

UPDATE book SET sync_status = 'LOCAL_ONLY' WHERE sync_status <> 'LOCAL_ONLY';
