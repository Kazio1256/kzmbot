-- Additive only; no existing data or settings are modified.
CREATE TABLE IF NOT EXISTS kzm_web_login (
 userid VARCHAR(40) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 code_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 issued_at BIGINT UNSIGNED NOT NULL,
 expires_at BIGINT UNSIGNED NOT NULL,
 PRIMARY KEY(userid), UNIQUE KEY code_hash(code_hash), KEY expires_at(expires_at)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS kzm_web_sessions (
 token_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
 userid VARCHAR(40) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 created_at BIGINT UNSIGNED NOT NULL,
 expires_at BIGINT UNSIGNED NOT NULL,
 last_seen BIGINT UNSIGNED NOT NULL,
 KEY uid(userid),KEY expires_at(expires_at)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS kzm_web_orders (
 pay_id INT PRIMARY KEY,
 userid VARCHAR(40) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 request_key CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL UNIQUE,
 quote_sig CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 title VARCHAR(255) NOT NULL,
 expires_at BIGINT UNSIGNED NOT NULL,
 card_issued_at BIGINT UNSIGNED NOT NULL DEFAULT 0,
 receipt_sha CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL UNIQUE,
 KEY uid(userid)
) ENGINE=InnoDB;
