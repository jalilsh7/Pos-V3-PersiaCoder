<?php
declare(strict_types=1);

$root = dirname(__DIR__);
$service = file_get_contents($root . '/v3/backend/src/Catalog/OptionStockRequirementService.php');
$controller = file_get_contents($root . '/v3/backend/src/Catalog/OptionStockRequirementController.php');
$entry = file_get_contents($root . '/v3/backend/public/index.php');
$lifecycle = file_get_contents($root . '/v3/backend/src/Orders/OrderInventoryLifecycleService.php');
$editor = file_get_contents($root . '/v3/frontend/src/features/catalog/OptionStockRequirementsEditor.tsx');
$assert = static function (bool $ok, string $message): void {
    if (!$ok) { fwrite(STDERR, $message . PHP_EOL); exit(1); }
};
$assert(str_contains($service, 'pos_option_stock_requirements') && str_contains($service, 'array_is_list'), 'Option requirement replacement must validate a list and persist tenant-scoped rules.');
$assert(str_contains($service, 'pos_stock_items') && str_contains($service, 'business_id=:business'), 'Stock item lookup must remain scoped to the current business.');
$assert(str_contains($service, 'beginTransaction') && str_contains($service, 'rollBack'), 'Replacing option requirements must be transactional.');
$assert(str_contains($entry, '/api/v1/catalog/options/{optionPublicId}/stock-requirements'), 'Option stock requirement routes are not wired.');
$assert(str_contains($lifecycle, 'INNER JOIN pos_option_stock_requirements osr') && str_contains($lifecycle, '$optionTracked->fetchColumn()'), 'Reservation, consume and release must account for option stock requirements.');
$assert(str_contains($editor, 'saveOptionStockRequirements') && str_contains($editor, 'getInventoryStockItems'), 'Catalog editor must load stock items and save option requirements.');
echo "V3 option stock management contract checks passed." . PHP_EOL;
