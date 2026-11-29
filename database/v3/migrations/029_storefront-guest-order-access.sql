-- Private guest contact snapshot and bearer-token access for storefront orders.
CREATE TABLE pos_storefront_guest_order_access (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  business_id BIGINT UNSIGNED NOT NULL,
  branch_id BIGINT UNSIGNED NOT NULL,
  order_id BIGINT UNSIGNED NOT NULL,
  recipient_name_snapshot VARCHAR(160) NOT NULL,
  recipient_phone_snapshot VARCHAR(32) NOT NULL,
  tracking_token_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  expires_at DATETIME(3) NOT NULL,
  revoked_at DATETIME(3) NULL,
  created_at DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  PRIMARY KEY (id),
  UNIQUE KEY uq_storefront_guest_access_order (business_id, branch_id, order_id),
  UNIQUE KEY uq_storefront_guest_access_token (tracking_token_hash),
  KEY idx_storefront_guest_access_expiry (expires_at, revoked_at),
  CONSTRAINT fk_storefront_guest_access_business FOREIGN KEY (business_id)
    REFERENCES pos_businesses(id) ON DELETE RESTRICT,
  CONSTRAINT fk_storefront_guest_access_branch FOREIGN KEY (business_id, branch_id)
    REFERENCES pos_branches(business_id, id) ON DELETE RESTRICT,
  CONSTRAINT fk_storefront_guest_access_order FOREIGN KEY (business_id, branch_id, order_id)
    REFERENCES pos_orders(business_id, branch_id, id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
