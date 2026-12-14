ALTER TABLE plants
 ADD COLUMN publication_state ENUM('published','draft','cancelled') NOT NULL DEFAULT 'published',
 ADD COLUMN draft_expires_at DATETIME(6) NULL,
 ADD INDEX draft_owner_state_expiry(user_id,publication_state,draft_expires_at),
 ADD CONSTRAINT draft_expiry_required CHECK(publication_state='published' OR draft_expires_at IS NOT NULL);
