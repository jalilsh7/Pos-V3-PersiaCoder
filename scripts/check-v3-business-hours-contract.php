<?php
declare(strict_types=1);

$root = dirname(__DIR__);
$service = file_get_contents($root . '/v3/backend/src/Storefront/BusinessHoursService.php');
$controller = file_get_contents($root . '/v3/backend/src/Storefront/BusinessHoursController.php');
$publicOrder = file_get_contents($root . '/v3/backend/src/Storefront/PublicStorefrontOrderController.php');
$routes = file_get_contents($root . '/v3/backend/public/index.php');
$migration = file_get_contents($root . '/database/v3/migrations/031_branch-channel-business-hours.sql');

$assert = static function (bool $condition, string $message): void {
    if (!$condition) {
        fwrite(STDERR, $message . PHP_EOL);
        exit(1);
    }
};

$assert(is_string($service) && str_contains($service, "private const CHANNELS = ['pos', 'storefront']"), 'Business hours must separate POS and storefront channels.');
$assert(str_contains($service, 'new DateTimeZone($timezoneName)') && str_contains($service, "format('N')"), 'Weekly schedule evaluation must use the branch effective timezone and ISO weekday.');
$assert(str_contains($service, 'pos_branch_business_hour_exceptions') && str_contains($service, 'pos_branch_business_hour_overrides'), 'Date exceptions and temporary overrides must be supported.');
$assert(str_contains($service, 'return false;') && str_contains($service, 'if (!is_array($schedule)) return false;'), 'Missing or invalid schedules must fail closed.');
$assert(is_string($publicOrder) && str_contains($publicOrder, 'isOpen($scope, \'storefront\')'), 'Guest checkout must enforce storefront opening hours.');
$assert(is_string($routes) && str_contains($routes, "'/api/v1/business-hours/weekly'") && str_contains($routes, "'/api/v1/business-hours/exceptions'") && str_contains($routes, "'/api/v1/business-hours/override'"), 'Business hours management routes are incomplete.');
$assert(is_string($migration) && str_contains($migration, 'uq_pos_branches_id_business') && str_contains($migration, 'JSON_VALID'), 'Business hours migration must preserve tenant scope and valid JSON.');

echo "V3 business-hours contract checks passed." . PHP_EOL;
