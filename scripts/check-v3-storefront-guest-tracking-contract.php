<?php
declare(strict_types=1);

$access = file_get_contents(__DIR__ . '/../v3/backend/src/Storefront/GuestOrderAccessService.php');
$order = file_get_contents(__DIR__ . '/../v3/backend/src/Orders/OrderService.php');
$controller = file_get_contents(__DIR__ . '/../v3/backend/src/Storefront/PublicStorefrontController.php');
$index = file_get_contents(__DIR__ . '/../v3/backend/public/index.php');
$migration = file_get_contents(__DIR__ . '/../database/v3/migrations/029_storefront-guest-order-access.sql');

$assert = static function (bool $condition, string $message): void {
    if (!$condition) {
        fwrite(STDERR, $message . PHP_EOL);
        exit(1);
    }
};

$assert(str_contains($access, 'random_bytes(self::TOKEN_BYTES)'), 'Guest tracking tokens must use cryptographically secure randomness.');
$assert(str_contains($access, "hash('sha256', " . '$token' . ")"), 'Only a digest of the guest tracking token may be stored.');
$assert(str_contains($access, 'TOKEN_BYTES = 32'), 'Guest tracking tokens must have 256 bits of entropy.');
$assert(str_contains($access, '$recipientNameLength > 160'), 'Guest contact name length must match the database snapshot column.');
$assert(str_contains($access, 'TOKEN_TTL_DAYS = 30'), 'Guest tracking credentials must expire.');
$assert(str_contains($access, 'revoked_at IS NULL AND expires_at > UTC_TIMESTAMP(3)'), 'Expired or revoked guest tracking credentials must not resolve.');
$assert(str_contains($access, 'WHERE business_id = :business_id AND branch_id = :branch_id'), 'Token resolution helper must require tenant and branch scope.');
$assert(str_contains($order, "guest_recipient_required"), 'Storefront takeaway orders must require a guest recipient name.');
$assert(str_contains($order, "guest_phone_invalid"), 'Storefront takeaway orders must require a valid guest phone.');
$assert(str_contains($order, "'guest_access' => " . '$guestAccess'), 'Guest order creation must return the one-time tracking credential.');
$assert(str_contains($controller, "x-storefront-tracking-token"), 'Tracking credentials must be sent in a request header, not URL parameters.');
$assert(str_contains($controller, "a.business_id = :business_id AND a.branch_id = :branch_id"), 'Tracking lookup must be scoped to the verified storefront branch.');
$assert(str_contains($controller, "o.source_channel = 'storefront'"), 'Tracking lookup must reject non-storefront orders.');
$assert(str_contains($controller, "->consume("), 'Guest order tracking must be rate limited.');
$assert(!str_contains($controller, 'recipient_phone_snapshot'), 'Guest tracking response must not expose recipient phone snapshots.');
$assert(str_contains($index, '$configuration->applicationKey'), 'The public storefront controller must receive the application key for rate-limit hashing.');
$assert(!str_contains($controller, 'private StorefrontRateLimiter $rateLimiter;\\n\\n'), 'The storefront controller source must not contain escaped newlines in PHP declarations.');
$assert(str_contains($index, "'/api/v1/storefront/order-tracking'"), 'The token-protected tracking route must be registered.');
$assert(str_contains($migration, 'UNIQUE KEY uq_storefront_guest_access_token (tracking_token_hash)'), 'Tracking token hashes must be unique.');
$assert(str_contains($migration, 'REFERENCES pos_orders(business_id, branch_id, id)'), 'Guest access records must be constrained to their scoped order.');

echo "V3 storefront guest tracking contract checks passed.\n";
