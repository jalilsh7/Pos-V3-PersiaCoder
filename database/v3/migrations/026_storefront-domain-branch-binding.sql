-- One online storefront per business, pinned to exactly one operational branch.
-- Explicit composite unique key is required by the storefront branch/business foreign key.
ALTER TABLE pos_branches ADD UNIQUE KEY uq_pos_branches_business_id_id (business_id, id);

-- Customer-owned domains remain unpublished until DNS ownership is verified.
CREATE TABLE pos_storefronts (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  business_id BIGINT UNSIGNED NOT NULL,
  branch_id BIGINT UNSIGNED NOT NULL,
  custom_domain VARCHAR(253) CHARACTER SET ascii COLLATE ascii_general_ci NULL,
  domain_verification_token_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
  domain_verification_requested_at DATETIME(3) NULL,
  domain_verified_at DATETIME(3) NULL,
  is_enabled TINYINT(1) NOT NULL DEFAULT 0,
  created_at DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  updated_at DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
  PRIMARY KEY (id),
  UNIQUE KEY uq_pos_storefronts_business (business_id),
  UNIQUE KEY uq_pos_storefronts_domain (custom_domain),
  KEY idx_pos_storefronts_branch (business_id, branch_id),
  CONSTRAINT fk_pos_storefronts_business FOREIGN KEY (business_id) REFERENCES pos_businesses(id) ON DELETE RESTRICT,
  CONSTRAINT fk_pos_storefronts_branch FOREIGN KEY (business_id, branch_id) REFERENCES pos_branches(business_id, id) ON DELETE RESTRICT,
  CONSTRAINT chk_pos_storefronts_enabled CHECK (is_enabled IN (0,1)),
  CONSTRAINT chk_pos_storefronts_domain_verification CHECK (
    (custom_domain IS NULL AND domain_verification_token_hash IS NULL AND domain_verification_requested_at IS NULL AND domain_verified_at IS NULL)
    OR
    (custom_domain IS NOT NULL AND domain_verification_token_hash IS NOT NULL AND domain_verification_requested_at IS NOT NULL)
  )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
