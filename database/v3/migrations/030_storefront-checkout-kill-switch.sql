-- Explicit kill switch: guest checkout stays disabled until hours, availability,
-- reservation and payment policies are implemented and reviewed.
ALTER TABLE pos_storefronts
  ADD COLUMN checkout_enabled TINYINT(1) NOT NULL DEFAULT 0 AFTER is_enabled,
  ADD CONSTRAINT chk_pos_storefronts_checkout_enabled CHECK (checkout_enabled IN (0,1));
