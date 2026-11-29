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
            'SELECT p.public_id, p.name, p.product_type, p.base_price_amount,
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
        $products = array_map(static fn (array $row): array => [
            'id' => (string) $row['public_id'],
            'name' => (string) $row['name'],
            'product_type' => (string) $row['product_type'],
            'base_price_amount' => (int) $row['base_price_amount'],
            'tax_rate_bps' => (int) $row['tax_rate_bps'],
            'category_id' => $row['category_id'] === null ? null : (string) $row['category_id'],
        ], $productsQuery->fetchAll(PDO::FETCH_ASSOC));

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
