ALTER TABLE plants ADD COLUMN photo_generation BIGINT UNSIGNED NOT NULL DEFAULT 0;
CREATE TABLE photo_uploads (
 id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
 user_id VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 plant_id VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 expected_revision BIGINT UNSIGNED NOT NULL,
 expected_generation BIGINT UNSIGNED NOT NULL,
 session_hash BINARY(32) NOT NULL,
 upload_key VARCHAR(255) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 byte_size INT UNSIGNED NOT NULL,
 state ENUM('issued','uploaded','prepared','committed','failed') NOT NULL DEFAULT 'issued',
 prepared_key VARCHAR(255) CHARACTER SET ascii COLLATE ascii_bin NULL,
 prepared_thumb_key VARCHAR(255) CHARACTER SET ascii COLLATE ascii_bin NULL,
 created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
 expires_at DATETIME(6) NOT NULL,
 INDEX(user_id,created_at), INDEX(user_id,state,expires_at),
 FOREIGN KEY(user_id,plant_id) REFERENCES plants(user_id,id),
 CHECK(byte_size BETWEEN 1 AND 5242880)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE photo_file_jobs (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 user_id VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 plant_id VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 storage_key VARCHAR(255) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 reason ENUM('superseded','detached','uncommitted') NOT NULL,
 created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
 UNIQUE(storage_key), INDEX(user_id,plant_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
