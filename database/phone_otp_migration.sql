-- Kadad Class: phone OTP authentication migration
-- Back up the database before running. Run once on the production database.
-- MySQL 5.7 compatible.

ALTER TABLE users
    ADD COLUMN phone VARCHAR(20) NULL AFTER email,
    ADD COLUMN phone_verified_at DATETIME NULL AFTER phone,
    MODIFY COLUMN email VARCHAR(255) NULL,
    MODIFY COLUMN password VARCHAR(255) NULL;

-- Keep the existing unique email index. MySQL permits multiple NULL values in a UNIQUE index.
ALTER TABLE users ADD UNIQUE KEY users_phone_unique (phone);

CREATE TABLE phone_otps (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    mobile VARCHAR(20) NOT NULL,
    purpose VARCHAR(20) NOT NULL,
    code_hash VARCHAR(255) NOT NULL,
    attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
    expires_at DATETIME NOT NULL,
    created_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    KEY phone_otps_lookup (mobile, purpose, id),
    KEY phone_otps_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
