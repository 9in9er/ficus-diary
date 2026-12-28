ALTER TABLE sessions MODIFY user_id VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin NULL;
ALTER TABLE sessions MODIFY auth_version BIGINT UNSIGNED NULL;
ALTER TABLE sessions ADD handle BINARY(16) NULL UNIQUE, ADD fresh_until DATETIME(6) NULL;
CREATE TABLE auth_policy (
 id TINYINT PRIMARY KEY, registration_open BOOLEAN NOT NULL DEFAULT FALSE,
 beta_limit INT UNSIGNED NOT NULL DEFAULT 15, CHECK(id=1), CHECK(beta_limit>0)
) ENGINE=InnoDB;
INSERT INTO auth_policy(id) VALUES(1);
CREATE TABLE user_quotas (
 user_id VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
 plant_limit INT UNSIGNED NOT NULL, upload_hourly INT UNSIGNED NOT NULL,
 upload_daily INT UNSIGNED NOT NULL, parallel_uploads INT UNSIGNED NOT NULL,
 FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB;
CREATE TABLE invitations (
 token_hash BINARY(32) PRIMARY KEY,
 email_normalized VARCHAR(254) COLLATE utf8mb4_bin NOT NULL,
 expires_at DATETIME(6) NOT NULL, consumed_at DATETIME(6) NULL,
 revoked_at DATETIME(6) NULL, created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
 INDEX(expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE auth_tokens (
 token_hash BINARY(32) PRIMARY KEY,
 user_id VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 purpose ENUM('verify_email','reset_password','email_change','activation','activation_email') NOT NULL,
 target_email VARCHAR(254) COLLATE utf8mb4_bin NULL,
 expires_at DATETIME(6) NOT NULL, consumed_at DATETIME(6) NULL,
 created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
 INDEX(user_id,purpose), INDEX(expires_at),
 FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE mail_outbox (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 user_id VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin NULL,
 invitation_hash BINARY(32) NULL,
 token_hash BINARY(32) NULL,
 encrypted_payload MEDIUMBLOB NULL,
 state ENUM('pending','leased','sent','failed') NOT NULL DEFAULT 'pending',
 attempts INT UNSIGNED NOT NULL DEFAULT 0,
 available_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
 expires_at DATETIME(6) NOT NULL, lease_until DATETIME(6) NULL,
 lease_id BINARY(16) NULL,
 created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
 INDEX(state,available_at), INDEX(expires_at),
 FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE,
 FOREIGN KEY(invitation_hash) REFERENCES invitations(token_hash) ON DELETE CASCADE,
 FOREIGN KEY(token_hash) REFERENCES auth_tokens(token_hash) ON DELETE CASCADE
) ENGINE=InnoDB;
