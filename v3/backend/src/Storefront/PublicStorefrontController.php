<?php
declare(strict_types=1);

namespace PersiaCoder\\PosV3\\Storefront;

use PDO;
use PersiaCoder\\PosV3\\Http\\HttpException;
use PersiaCoder\\PosV3\\Http\\Request;
use PersiaCoder\\PosV3\\Http\\Response;

/**
 * Public read-only storefront entry point.
 *
 * The tenant and branch are resolved exclusively from the verified Host header
 * mapping; public request parameters can never select a business or branch.
 */
final readonly class PublicStorefrontController
{
    public function __construct(private PDO $connection) {}

    public function catalog(Request $request): Response
    {
        $host = $this->normalizeHost($request->header('host') ?? '');
        if ($host === '') {
            throw new HttpException(400, 'storefront_host_invalid', 'درخواست دامنه معتبر ندارد.');
        }

        $statement = $this->connection->prepare(
            'SELECT s.business_id, s.branch_id, b.public_id AS branch_public_id, b.name AS branch_name
             FROM pos_storefronts s
             INNER JOIN pos_branches b
               ON b.id = s.branch_id AND b.business_id = s.business_id AND b.is_active = 1
             WHERE s.custom_domain = :domain
               AND s.domain_verified_at IS NOT NULL
               AND s.is_enabled = 1
             LIMIT 1'
        );
        $statement->execute(['domain' => $host]);
        $storefront = $statement->fetch(PDO::FETCH_ASSOC);
        if ($storefront === false) {
            throw new HttpException(404, 'storefront_not_found', 'فروشگاه فعالی برای این دامنه پیدا نشد.');
        }

        $businessId = (int) $storefront['business_id'];
        $categoriesQuery = $this->connection->prepare(
            'SELECT c.public_id, c.name, c.sort_order, p.public_id AS parent_public_id
             FROM pos_categories c
             LEFT JOIN pos_categories p
               ON p.id = c.parent_id AND p.business_id = c.business_id AND p.is_active = 1
             WHERE c.business_id = :business_id AND c.is_active = 1
             ORDER BY c.sort_order ASC, c.name ASC, c.id ASC'
        );
        $categoriesQuery->execute(['business_id' => $businessId]);
        $categories = array_map(static fn (array $row): array => [
            'id' => (string) $row['public_id'],
            'name' => (string) $row['name'],
            'parent_id' => $row['parent_public_id'] === null ? null : (string) $row['parent_public_id'],
        ], $categoriesQuery->fetchAll(PDO::FETCH_ASSOC));

        $productsQuery = $this->connection->prepare(
            'SELECT p.id, p.public_id, p.name, p.product_type, p.base_price_amount,
                    p.tax_rate_bps, c.public_id AS category_id
             FROM pos_products p
             LEFT JOIN pos_categories c
               ON c.id = p.category_id AND c.business_id = p.business_id AND c.is_active = 1
             WHERE p.business_id = :business_id
               AND p.archived_at IS NULL
               AND p.is_active = 1
               AND (p.category_id IS NULL OR c.id IS NOT NULL)
             ORDER BY c.sort_order ASC, p.name ASC, p.id ASC
             LIMIT 500'
        );
        $productsQuery->execute(['business_id' => $businessId]);
        $productRows = $productsQuery->fetchAll(PDO::FETCH_ASSOC);
        $productIds = [];
        $products = [];
        foreach ($productRows as $row) {
            $productId = (int) $row['id'];
            $productIds[] = $productId;
            $products[(string) $row['public_id']] = [
                'id' => (string) $row['public_id'],
                'name' => (string) $row['name'],
                'product_type' => (string) $row['product_type'],
                'base_price_amount' => (int) $row['base_price_amount'],
                'tax_rate_bps' => (int) $row['tax_rate_bps'],
                'category_id' => $row['category_id'] === null ? null : (string) $row['category_id'],
                'variants' => [],
                'option_groups' => [],
            ];
        }

        // Public catalog choices are always read from the same business scope.
        // Empty product lists skip the IN queries entirely.
        if ($productIds !== []) {
            $placeholders = implode(',', array_fill(0, count($productIds), '?'));
            $variantsQuery = $this->connection->prepare(
                'SELECT v.product_id, v.public_id, v.name, v.price_delta_amount
                 FROM pos_product_variants v
                 WHERE v.business_id = ? AND v.product_id IN (' . $placeholders . ')
                   AND v.is_active = 1
                 ORDER BY v.product_id ASC, v.name ASC, v.id ASC'
            );
            $variantsQuery->execute(array_merge([$businessId], $productIds));
            $productKeyById = [];
            foreach ($productRows as $row) {
                $productKeyById[(int) $row['id']] = (string) $row['public_id'];
            }
            foreach ($variantsQuery->fetchAll(PDO::FETCH_ASSOC) as $variant) {
                $key = $productKeyById[(int) $variant['product_id']] ?? null;
                if ($key !== null) {
                    $products[$key]['variants'][] = [
                        'id' => (string) $variant['public_id'],
                        'name' => (string) $variant['name'],
                        'price_delta_amount' => (int) $variant['price_delta_amount'],
                    ];
                }
            }

            $groupsQuery = $this->connection->prepare(
                'SELECT pg.product_id, g.id AS group_internal_id, g.public_id, g.name,
                        g.selection_type, g.min_select, g.max_select, g.is_required_default,
                        pg.sort_order, pg.is_required
                 FROM pos_product_option_groups pg
                 INNER JOIN pos_option_groups g
                   ON g.id = pg.option_group_id AND g.business_id = pg.business_id
                 WHERE pg.business_id = ? AND pg.product_id IN (' . $placeholders . ')
                   AND g.is_active = 1
                 ORDER BY pg.product_id ASC, pg.sort_order ASC, g.name ASC, g.id ASC'
            );
            $groupsQuery->execute(array_merge([$businessId], $productIds));
            $groupRows = $groupsQuery->fetchAll(PDO::FETCH_ASSOC);
            $groupKeys = [];
            foreach ($groupRows as $group) {
                $key = $productKeyById[(int) $group['product_id']] ?? null;
                if ($key === null) continue;
                $groupId = (int) $group['group_internal_id'];
                $groupKeys[$groupId] = [$key, count($products[$key]['option_groups'])];
                $products[$key]['option_groups'][] = [
                    'id' => (string) $group['public_id'],
                    'name' => (string) $group['name'],
                    'selection_type' => (string) $group['selection_type'],
                    'min_select' => (int) $group['min_select'],
                    'max_select' => (int) $group['max_select'],
                    'is_required' => (bool) $group['is_required'] || (bool) $group['is_required_default'],
                    'options' => [],
                ];
            }

            if ($groupKeys !== []) {
                $groupIds = array_keys($groupKeys);
                $groupPlaceholders = implode(',', array_fill(0, count($groupIds), '?'));
                $optionsQuery = $this->connection->prepare(
                    'SELECT o.group_id, o.public_id, o.name, o.price_delta_amount
                     FROM pos_options o
                     WHERE o.business_id = ? AND o.group_id IN (' . $groupPlaceholders . ')
                       AND o.is_active = 1
                     ORDER BY o.group_id ASC, o.name ASC, o.id ASC'
                );
                $optionsQuery->execute(array_merge([$businessId], $groupIds));
                foreach ($optionsQuery->fetchAll(PDO::FETCH_ASSOC) as $option) {
                    $mapping = $groupKeys[(int) $option['group_id']] ?? null;
                    if ($mapping === null) continue;
                    [$productKey, $groupIndex] = $mapping;
                    $products[$productKey]['option_groups'][$groupIndex]['options'][] = [
                        'id' => (string) $option['public_id'],
                        'name' => (string) $option['name'],
                        'price_delta_amount' => (int) $option['price_delta_amount'],
                    ];
                }
            }
        }
        $products = array_values($products);

        return Response::success([
            'storefront' => [
                'branch_id' => (string) $storefront['branch_public_id'],
                'branch_name' => (string) $storefront['branch_name'],
            ],
            'categories' => $categories,
            'products' => $products,
        ]);
    }

    private function normalizeHost(string $host): string
    {
        $host = strtolower(trim($host));
        if ($host === '' || strlen($host) > 260 || str_contains($host, ',')
            || str_contains($host, '/') || str_contains($host, '@')) {
            return '';
        }
        // A Host header may include a conventional port. IPv6 literals are not
        // accepted as storefront domains; only configured DNS names are valid.
        if (substr_count($host, ':') === 1) {
            [$host, $port] = explode(':', $host, 2);
            if ($port === '' || !ctype_digit($port) || (int) $port > 65535) return '';
        } elseif (str_contains($host, ':')) {
            return '';
        }
        $host = rtrim($host, '.');
        if ($host === '' || strlen($host) > 253 || filter_var($host, FILTER_VALIDATE_IP) !== false) return '';
        $labels = explode('.', $host);
        if (count($labels) < 2) return '';
        foreach ($labels as $label) {
            if ($label === '' || strlen($label) > 63
                || !preg_match('/^[a-z0-9](?:[a-z0-9-]*[a-z0-9])?$/', $label)) return '';
        }
        return $host;
    }
}
