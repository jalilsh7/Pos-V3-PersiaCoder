-- Allow public storefront requests to use tenant/branch-scoped idempotency
-- without inventing an authenticated employee identity. Existing authenticated
-- records retain their actor-derived scope_hash and remain collision-isolated.
ALTER TABLE app_idempotency_keys
  ADD KEY idx_idempotency_actor (actor_user_id),
  DROP INDEX uq_idempotency_scope_key,
  MODIFY COLUMN actor_user_id BIGINT UNSIGNED NULL,
  ADD UNIQUE KEY uq_idempotency_scope_key (business_id, scope_hash, endpoint_code, key_hash);
