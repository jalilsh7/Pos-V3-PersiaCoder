-- Fixed-window abuse protection for public storefront write operations.
-- The caller supplies only REMOTE_ADDR (never an untrusted forwarded header).
CREATE TABLE pos_storefront_rate_limits (
  business_id BIGINT UNSIGNED NOT NULL,
  branch_id BIGINT UNSIGNED NOT NULL,
  purpose_code VARCHAR(40) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  identifier_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  window_started_at DATETIME(3) NOT NULL,
  attempt_count SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  blocked_until DATETIME(3) NULL,
  updated_at DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
  PRIMARY KEY (business_id, branch_id, purpose_code, identifier_hash),
  KEY idx_storefront_rate_limits_cleanup (updated_at),
  CONSTRAINT fk_storefront_rate_limits_business FOREIGN KEY (business_id)
    REFERENCES pos_businesses(id) ON DELETE CASCADE,
  CONSTRAINT fk_storefront_rate_limits_branch FOREIGN KEY (business_id, branch_id)
    REFERENCES pos_branches(business_id, id) ON DELETE CASCADE,
  CONSTRAINT chk_storefront_rate_limits_attempts CHECK (attempt_count <= 65535)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
