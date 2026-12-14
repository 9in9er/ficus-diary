ALTER TABLE photo_uploads
 ADD COLUMN upload_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
 ADD COLUMN prepared_metadata JSON NULL,
 ADD COLUMN committed_receipt JSON NULL;
