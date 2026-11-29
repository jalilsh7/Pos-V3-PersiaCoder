<?php
declare(strict_types=1);

$service = file_get_contents(__DIR__ . '/../v3/backend/src/Storefront/StorefrontRateLimiter.php');
$migration = file_get_contents(__DIR__ . '/../database/v3/migrations/028_storefront-rate-limits.sql');

$assert = static function (bool $condition, string $message): void {
    if (!$condition) {
        fwrite(STDERR, $message . PHP_EOL);
        exit(1);
    }
};

$assert(str_contains($service, 'REMOTE_ADDR'), 'Rate limiter documentation must require the trusted server remote address.');
$assert(str_contains($service, 'FILTER_VALIDATE_IP'), 'Rate limiter must reject invalid client IP values.');
$assert(str_contains($service, "hash_hmac("), 'Rate limiter identifiers must be keyed hashes.');
$assert(str_contains($service, 'FOR UPDATE'), 'Rate limiter updates must lock the counter row.');
$assert(str_contains($service, 'MAX_ATTEMPTS = 8'), 'Rate limiter must enforce a bounded request count.');
$assert(str_contains($service, 'BLOCK_SECONDS = 300') === false, 'The limiter must not advertise an unused block-duration constant.');
$assert(str_contains($service, 'INTERVAL 5 MINUTE'), 'Rate limiter must persist a five-minute block window.');
$assert(str_contains($service, 'return $blocked;'), 'Rate limiter must commit the block counter before returning a 429 response.');
$assert(str_contains($service, 'storefront_rate_limited'), 'Rate limiter must return a stable 429 error code.');
$assert(str_contains($migration, 'PRIMARY KEY (business_id, branch_id, purpose_code, identifier_hash)'), 'Rate-limit counters must be isolated by tenant, branch, purpose and hashed identifier.');
$assert(str_contains($migration, 'FOREIGN KEY (business_id, branch_id)'), 'Rate-limit rows must be constrained to a valid branch in the same business.');

echo "V3 storefront rate-limit contract checks passed.\n";
