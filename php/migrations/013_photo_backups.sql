CREATE TABLE photo_backups (
 id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
 state ENUM('capturing','ready','verified','released','cancelled') NOT NULL,
 manifest_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
 item_count INT UNSIGNED NOT NULL DEFAULT 0,
 created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
 sealed_at DATETIME(6) NULL,
 verified_at DATETIME(6) NULL,
 finished_at DATETIME(6) NULL,
 last_error VARCHAR(48) CHARACTER SET ascii COLLATE ascii_bin NULL,
 INDEX(state,created_at)
) ENGINE=InnoDB;
CREATE TABLE photo_backup_items (
 backup_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 user_id VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 plant_id VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 generation BIGINT UNSIGNED NOT NULL,
 variant ENUM('original','thumbnail') NOT NULL,
 storage_key VARCHAR(255) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 byte_size INT UNSIGNED NOT NULL,
 sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 copied_at DATETIME(6) NULL,
 PRIMARY KEY(backup_id,storage_key),
 UNIQUE(backup_id,user_id,plant_id,variant),
 INDEX(storage_key,backup_id), INDEX(user_id,plant_id,backup_id),
 FOREIGN KEY(backup_id) REFERENCES photo_backups(id),
 CHECK(byte_size BETWEEN 12 AND 5242880)
) ENGINE=InnoDB;
CREATE TRIGGER photo_backup_header_immutable BEFORE UPDATE ON photo_backups FOR EACH ROW SET NEW.id=OLD.id,NEW.manifest_sha256=IF(OLD.manifest_sha256 IS NULL,NEW.manifest_sha256,OLD.manifest_sha256),NEW.item_count=IF(OLD.manifest_sha256 IS NULL,NEW.item_count,OLD.item_count);
CREATE TRIGGER photo_backup_header_retained BEFORE DELETE ON photo_backups FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='backup history retained';
CREATE TRIGGER photo_backup_item_immutable BEFORE UPDATE ON photo_backup_items FOR EACH ROW SET NEW.backup_id=OLD.backup_id,NEW.user_id=OLD.user_id,NEW.plant_id=OLD.plant_id,NEW.generation=OLD.generation,NEW.variant=OLD.variant,NEW.storage_key=OLD.storage_key,NEW.byte_size=OLD.byte_size,NEW.sha256=OLD.sha256;
CREATE TRIGGER photo_backup_item_retained BEFORE DELETE ON photo_backup_items FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='backup manifest retained';
CREATE TRIGGER photo_backup_item_sealed BEFORE INSERT ON photo_backup_items FOR EACH ROW SET NEW.backup_id=IF((SELECT state FROM photo_backups WHERE id=NEW.backup_id)='capturing',NEW.backup_id,NULL);
