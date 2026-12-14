ALTER TABLE photo_file_jobs
 ADD COLUMN source_upload_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NULL,
 ADD COLUMN eligible_at DATETIME(6) NOT NULL DEFAULT (CURRENT_TIMESTAMP(6) + INTERVAL 1 DAY),
 ADD COLUMN state ENUM('pending','leased','done','diagnostic') NOT NULL DEFAULT 'pending',
 ADD COLUMN attempts INT UNSIGNED NOT NULL DEFAULT 0,
 ADD COLUMN lease_token CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NULL,
 ADD COLUMN lease_until DATETIME(6) NULL,
 ADD COLUMN next_attempt_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
 ADD COLUMN last_error VARCHAR(48) CHARACTER SET ascii COLLATE ascii_bin NULL,
 ADD COLUMN completed_at DATETIME(6) NULL,
 ADD INDEX cleanup_ready(state,eligible_at,next_attempt_at,id),
 ADD INDEX cleanup_owner_ready(user_id,state,eligible_at,next_attempt_at,id),
 ADD INDEX cleanup_expired(state,lease_until,id);
ALTER TABLE photo_uploads
 ADD COLUMN cleanup_safe_at DATETIME(6) NULL,
 ADD INDEX cleanup_parent_state(user_id,plant_id,state,id),
 ADD INDEX cleanup_upload_key(upload_key),
 ADD INDEX cleanup_prepared_key(prepared_key),
 ADD INDEX cleanup_thumb_key(prepared_thumb_key);
UPDATE photo_uploads SET cleanup_safe_at=UTC_TIMESTAMP(6) WHERE state IN ('committed','failed');
ALTER TABLE plants
 ADD INDEX cleanup_photo_key(photo_key),
 ADD INDEX cleanup_photo_thumb_key(photo_thumb_key);
