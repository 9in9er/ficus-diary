CREATE TABLE users (
 id VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
 email VARCHAR(254) NOT NULL,
 email_normalized VARCHAR(254) COLLATE utf8mb4_bin NOT NULL UNIQUE,
 password_hash VARCHAR(255) CHARACTER SET ascii NULL,
 status ENUM('pending_activation','active','blocked','deleting') NOT NULL DEFAULT 'pending_activation',
 role ENUM('member','admin') NOT NULL DEFAULT 'member',
 email_verified_at DATETIME(6) NULL,
 auth_version BIGINT UNSIGNED NOT NULL DEFAULT 1,
 revision BIGINT UNSIGNED NOT NULL DEFAULT 1,
 plant_limit_override INT UNSIGNED NULL,
 CHECK(plant_limit_override IS NULL OR plant_limit_override>0),
 source_data JSON NOT NULL,
 created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE user_settings (
 user_id VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
 timezone VARCHAR(64) CHARACTER SET ascii NOT NULL,
 preferences JSON NOT NULL,
 revision BIGINT UNSIGNED NOT NULL DEFAULT 1,
 FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE plants (
 id VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
 user_id VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 name VARCHAR(255) NOT NULL, description TEXT NULL, links JSON NOT NULL,
 price DECIMAL(15,2) NULL, price_raw JSON NULL,
 sale_price DECIMAL(15,2) NULL,
 acquired_at DATE NULL, sold_at DATE NULL, deleted_at DATETIME(6) NULL,
 created_at DATETIME(6) NULL,
 is_wishlisted BOOLEAN NOT NULL DEFAULT FALSE,
 hidden BOOLEAN NOT NULL DEFAULT FALSE, pinned BOOLEAN NOT NULL DEFAULT FALSE,
 replanted BOOLEAN NOT NULL DEFAULT FALSE,
 watering_settings JSON NULL, watering_check_override JSON NULL,
 care_state JSON NOT NULL, care_history_version INT UNSIGNED NULL,
 care_history_revision BIGINT UNSIGNED NOT NULL DEFAULT 0,
 photo_key VARCHAR(255) CHARACTER SET ascii COLLATE ascii_bin NULL,
 photo_thumb_key VARCHAR(255) CHARACTER SET ascii COLLATE ascii_bin NULL,
 external_photo_url TEXT NULL,
 source_data JSON NOT NULL,
 revision BIGINT UNSIGNED NOT NULL DEFAULT 1,
 UNIQUE(user_id,id),
 INDEX(user_id,deleted_at,is_wishlisted,sold_at,id),
 INDEX(user_id,created_at,id),
 CHECK(price IS NULL OR price BETWEEN 0 AND 1000000000000.00),
 CHECK(sale_price IS NULL OR sale_price BETWEEN 0 AND 1000000000000.00),
 FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE notes (
 user_id VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 plant_id VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 id VARCHAR(128) COLLATE utf8mb4_bin NOT NULL,
 body TEXT NOT NULL, created_at DATETIME(6) NULL,
 ordinal INT UNSIGNED NOT NULL, revision BIGINT UNSIGNED NOT NULL DEFAULT 1,
 source_data JSON NOT NULL,
 PRIMARY KEY(plant_id,id), INDEX(user_id,plant_id,ordinal), INDEX(user_id,plant_id,created_at,id),
 FOREIGN KEY(user_id,plant_id) REFERENCES plants(user_id,id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE care_events (
 user_id VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 plant_id VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 id VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 type ENUM('watering','fertilizing','soilCheck','checkPostponed') NOT NULL,
 source_at VARCHAR(40) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 at_kind ENUM('date','instant') NOT NULL,
 occurred_at DATETIME(6) NULL, event_day DATE NOT NULL,
 payload JSON NOT NULL, deleted BOOLEAN NOT NULL DEFAULT FALSE,
 revision BIGINT UNSIGNED NOT NULL DEFAULT 1, source_data JSON NOT NULL,
 PRIMARY KEY(plant_id,id),
 INDEX(user_id,deleted,event_day,plant_id,id),
 INDEX(user_id,plant_id,type,deleted,event_day,id),
 CHECK((at_kind='date' AND occurred_at IS NULL) OR (at_kind='instant' AND occurred_at IS NOT NULL)),
 FOREIGN KEY(user_id,plant_id) REFERENCES plants(user_id,id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
