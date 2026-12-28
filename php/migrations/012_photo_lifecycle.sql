ALTER TABLE plants
 ADD COLUMN draft_cleanup_safe_at DATETIME(6) NULL,
 ADD COLUMN draft_finalized_at DATETIME(6) NULL,
 ADD INDEX lifecycle_drafts(publication_state,draft_finalized_at,id),
 ADD INDEX lifecycle_owner_drafts(user_id,publication_state,draft_finalized_at,id),
 ADD CONSTRAINT finalized_draft_fence CHECK(draft_finalized_at IS NULL OR (publication_state='cancelled' AND draft_cleanup_safe_at IS NOT NULL AND photo_key IS NULL AND photo_thumb_key IS NULL AND external_photo_url IS NULL));
ALTER TABLE photo_uploads ADD INDEX lifecycle_owner_ticket(user_id,id);
ALTER TABLE photo_file_jobs MODIFY COLUMN storage_key VARCHAR(320) CHARACTER SET ascii COLLATE ascii_bin NOT NULL;
