ALTER TABLE auth_tokens MODIFY purpose ENUM('verify_email','reset_password','email_change','activation','activation_email','delete_account') NOT NULL,
 ADD COLUMN session_handle BINARY(16) NULL;
ALTER TABLE invitations ADD INDEX deletion_email(email_normalized);
ALTER TABLE admin_actions ADD INDEX deletion_owner(user_id);

CREATE TABLE account_deletions (
 owner_digest BINARY(32) PRIMARY KEY,
 user_id VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin NULL UNIQUE,
 phase ENUM('detach','intents','tickets','inventory','cleanup','verify','purge','done') NOT NULL DEFAULT 'detach',
 position_token VARCHAR(8192) CHARACTER SET ascii NULL,
 last_error VARCHAR(48) CHARACTER SET ascii NULL,
 checked_at DATETIME(6) NULL,
 requested_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
 completed_at DATETIME(6) NULL,
 INDEX(checked_at,requested_at)
) ENGINE=InnoDB;
