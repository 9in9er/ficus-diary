CREATE TABLE sessions (
 token_hash BINARY(32) PRIMARY KEY,
 user_id VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 auth_version BIGINT UNSIGNED NOT NULL,
 csrf_hash BINARY(32) NOT NULL,
 created_at DATETIME(6) NOT NULL,
 last_seen_at DATETIME(6) NOT NULL,
 idle_expires_at DATETIME(6) NOT NULL,
 absolute_expires_at DATETIME(6) NOT NULL,
 INDEX(user_id), INDEX(idle_expires_at), INDEX(absolute_expires_at),
 FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB;
CREATE TABLE rate_buckets (
 bucket_hash BINARY(32) NOT NULL,
 window_start BIGINT UNSIGNED NOT NULL,
 hits INT UNSIGNED NOT NULL,
 expires_at DATETIME(6) NOT NULL,
 PRIMARY KEY(bucket_hash,window_start), INDEX(expires_at)
) ENGINE=InnoDB;
