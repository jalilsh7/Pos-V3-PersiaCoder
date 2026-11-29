<?php
declare(strict_types=1);

$root = dirname(__DIR__);
$lifecycle = file_get_contents($root . '/v3/backend/src/Orders/OrderInventoryLifecycleService.php');
$migration = file_get_contents($root . '/database/v3/migrations/032_option-stock-requirements.sql');
$assert = static function (bool $ok, string $message): void {
    if (!$ok) { fwrite(STDERR, $message . PHP_EOL); exit(1); }
};
$assert(is_string($migration) && str_contains($migration, 'pos_option_stock_requirements'), 'Option stock requirement table is missing.');
$assert(str_contains($migration, 'FOREIGN KEY (business_id, option_id)') && str_contains($migration, 'FOREIGN KEY (business_id, stock_item_id)'), 'Option stock requirements must enforce tenant ownership.');
$assert(str_contains($migration, 'CHECK (quantity > 0)') && str_contains($migration, 'CHECK (waste_percent >= 0'), 'Option stock quantities and waste must be constrained.');
$assert(is_string($lifecycle) && str_contains($lifecycle, 'INNER JOIN pos_option_stock_requirements osr'), 'Order reservation must load selected option stock usage.');
$assert(str_contains($lifecycle, "'version_id' => null") && str_contains($lifecycle, "if (" . '$source' . "['version_id'] !== null)"), 'Option-only stock allocations must not fabricate a product recipe version.');
$assert(str_contains($lifecycle, '$optionTracked->fetchColumn()') && str_contains($lifecycle, 'stock_reservation_missing'), 'Consumption must reject missing reservations for option-tracked orders.');
echo "V3 option stock reservation contract checks passed." . PHP_EOL;
