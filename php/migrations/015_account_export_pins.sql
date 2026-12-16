CREATE TABLE account_export_pins (
 export_id BINARY(16) NOT NULL,
 storage_key VARCHAR(255) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 user_id VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 plant_id VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 expires_at DATETIME(6) NOT NULL,
 PRIMARY KEY(export_id,storage_key),
 INDEX(storage_key,expires_at),
 INDEX(user_id,plant_id,expires_at),
 INDEX(expires_at)
) ENGINE=InnoDB;
