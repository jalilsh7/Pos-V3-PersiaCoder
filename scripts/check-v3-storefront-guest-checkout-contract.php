<?php
declare(strict_types=1);

$controller = file_get_contents(__DIR__ . '/../v3/backend/src/Storefront/PublicStorefrontOrderController.php');
$request = file_get_contents(__DIR__ . '/../v3/backend/src/Http/Request.php');
$index = file_get_contents(__DIR__ . '/../v3/backend/public/index.php');
$migration = file_get_contents(__DIR__ . '/../database/v3/migrations/030_storefront-checkout-kill-switch.sql');

$assert = static function (bool $condition, string $message): void {
    if (!$condition) {
        fwrite(STDERR, $message . PHP_EOL);
        exit(1);
    }
};

$assert(str_contains($controller, "attribute('is_https') !== true"), 'Guest checkout must require trusted HTTPS state.');
$assert(str_contains($controller, 's.checkout_enabled = 1'), 'Guest checkout must require the explicit checkout kill switch.');
$assert(str_contains($controller, "'/^[A-Za-z0-9._~-]{32,128}$/'"), 'Guest checkout must require a high-entropy idempotency key.');
$assert(str_contains($controller, "->consume(" . '$scope' . ", " . '$remoteIp' . ", 'order')"), 'Guest order writes must be rate limited before order creation.');
$assert(str_contains($controller, "'source_channel'] = 'storefront'"), 'Public clients must not choose an alternate order channel.');
$assert(str_contains($controller, '$this->orders->create('), 'Guest checkout must use the shared OrderService.');
$assert(str_contains($request, "'is_https' => isset(" . '$_SERVER' . "['HTTPS'])"), 'HTTPS state must come from the web server, not forwarded headers.');
$assert(str_contains($index, '[$originMiddleware]'), 'Guest checkout route must enforce same-origin requests.');
$assert(str_contains($index, "'/api/v1/storefront/orders'"), 'The public guest checkout route must be registered.');
$assert(str_contains($migration, 'checkout_enabled TINYINT(1) NOT NULL DEFAULT 0'), 'Checkout must remain disabled by default.');
$assert(str_contains($migration, 'CHECK (checkout_enabled IN (0,1))'), 'Checkout kill switch must be constrained to boolean values.');

echo "V3 storefront guest checkout safety contract checks passed.\n";
