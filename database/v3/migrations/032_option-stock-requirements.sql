-- Optional catalog options can consume stock independently of the base product recipe.
-- Quantities are expressed in the stock item's base unit and snapshotted at order acceptance.
CREATE TABLE pos_option_stock_requirements (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  business_id BIGINT UNSIGNED NOT NULL,
  option_id BIGINT UNSIGNED NOT NULL,
  stock_item_id BIGINT UNSIGNED NOT NULL,
  quantity DECIMAL(18,6) NOT NULL,
  waste_percent DECIMAL(7,4) NOT NULL DEFAULT 0,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  created_at DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  updated_at DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
  PRIMARY KEY (id),
  UNIQUE KEY uq_option_stock_requirement (business_id, option_id, stock_item_id),
  KEY idx_option_stock_requirement_active (business_id, option_id, is_active),
  CONSTRAINT fk_option_stock_requirement_option
    FOREIGN KEY (business_id, option_id) REFERENCES pos_options(business_id, id) ON DELETE RESTRICT,
  CONSTRAINT fk_option_stock_requirement_item
    FOREIGN KEY (business_id, stock_item_id) REFERENCES pos_stock_items(business_id, id) ON DELETE RESTRICT,
  CONSTRAINT chk_option_stock_requirement_quantity CHECK (quantity > 0),
  CONSTRAINT chk_option_stock_requirement_waste CHECK (waste_percent >= 0 AND waste_percent <= 100),
  CONSTRAINT chk_option_stock_requirement_active CHECK (is_active IN (0,1))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
