-- Branch-local channel schedules. Empty schedules mean closed, never implicitly open.
ALTER TABLE pos_branches ADD UNIQUE KEY uq_pos_branches_id_business (id, business_id);
CREATE TABLE pos_branch_business_hours (
  business_id BIGINT UNSIGNED NOT NULL,
  branch_id BIGINT UNSIGNED NOT NULL,
  weekly_schedule JSON NOT NULL,
  updated_at DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
  PRIMARY KEY (business_id, branch_id),
  CONSTRAINT fk_branch_business_hours_branch
    FOREIGN KEY (branch_id, business_id) REFERENCES pos_branches(id, business_id) ON DELETE RESTRICT,
  CONSTRAINT chk_branch_business_hours_json CHECK (JSON_VALID(weekly_schedule))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE pos_branch_business_hour_exceptions (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  business_id BIGINT UNSIGNED NOT NULL,
  branch_id BIGINT UNSIGNED NOT NULL,
  channel_code VARCHAR(20) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  local_date DATE NOT NULL,
  is_closed TINYINT(1) NOT NULL DEFAULT 0,
  windows_json JSON NOT NULL,
  note VARCHAR(240) NULL,
  created_at DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  updated_at DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
  PRIMARY KEY (id),
  UNIQUE KEY uq_branch_hours_exception (business_id, branch_id, channel_code, local_date),
  KEY idx_branch_hours_exception_date (branch_id, local_date),
  CONSTRAINT fk_branch_hours_exception_branch
    FOREIGN KEY (branch_id, business_id) REFERENCES pos_branches(id, business_id) ON DELETE RESTRICT,
  CONSTRAINT chk_branch_hours_exception_channel CHECK (channel_code IN ('pos','storefront')),
  CONSTRAINT chk_branch_hours_exception_closed CHECK (is_closed IN (0,1)),
  CONSTRAINT chk_branch_hours_exception_json CHECK (JSON_VALID(windows_json))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE pos_branch_business_hour_overrides (
  business_id BIGINT UNSIGNED NOT NULL,
  branch_id BIGINT UNSIGNED NOT NULL,
  channel_code VARCHAR(20) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  state_code VARCHAR(10) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  starts_at DATETIME(3) NOT NULL,
  expires_at DATETIME(3) NOT NULL,
  updated_at DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
  PRIMARY KEY (business_id, branch_id, channel_code),
  CONSTRAINT fk_branch_hours_override_branch
    FOREIGN KEY (branch_id, business_id) REFERENCES pos_branches(id, business_id) ON DELETE RESTRICT,
  CONSTRAINT chk_branch_hours_override_channel CHECK (channel_code IN ('pos','storefront')),
  CONSTRAINT chk_branch_hours_override_state CHECK (state_code IN ('open','closed')),
  CONSTRAINT chk_branch_hours_override_range CHECK (expires_at > starts_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
