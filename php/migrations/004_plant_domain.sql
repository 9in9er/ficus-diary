CREATE TABLE domain_operations (
 user_id VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 route_hash BINARY(32) NOT NULL,
 request_key VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 request_hash BINARY(32) NOT NULL,
 response_code SMALLINT UNSIGNED NOT NULL,
 response_data JSON NOT NULL,
 created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
 PRIMARY KEY(user_id,route_hash,request_key),
 FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB;
CREATE TABLE file_cleanup_intents (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 owner_id VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 plant_id VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 reference_snapshot JSON NOT NULL,
 state ENUM('held') NOT NULL DEFAULT 'held',
 created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
 INDEX(owner_id,plant_id)
) ENGINE=InnoDB;
