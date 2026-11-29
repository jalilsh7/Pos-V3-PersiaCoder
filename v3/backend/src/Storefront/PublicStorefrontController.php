<?php
declare(strict_types=1);

namespace PersiaCoder\PosV3\Storefront;

use PDO;
use PersiaCoder\PosV3\Http\HttpException;
use PersiaCoder\PosV3\Http\Request;
use PersiaCoder\PosV3\Http\Response;
use PersiaCoder\PosV3\Infrastructure\Storage\PrivateMediaStorage;

/**
 * Public read-only storefront entry point.
 *
 * The tenant and branch are resolved exclusively from the verified Host header
 * mapping; public request parameters can never select a business or branch.
 */
final readonly class PublicStorefrontController
{
    private StorefrontRateLimiter $rateLimiter;\n\n    public function __construct(private PDO $connection, private PrivateMediaStorage $storage, string $applicationKey)\n    {\n        $this->rateLimiter = new StorefrontRateLimiter($this->connection, $applicationKey);\n    }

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
            'SELECT c.public_id, c.name, c.sort_order, p.public_id AS parent_public_id,
                    cm_asset.public_id AS image_public_id
             FROM pos_categories c
             LEFT JOIN pos_categories p
               ON p.id = c.parent_id AND p.business_id = c.business_id AND p.is_active = 1
             LEFT JOIN pos_category_media cm ON cm.business_id = c.business_id AND cm.category_id = c.id
             LEFT JOIN pos_media_assets cm_asset ON cm_asset.id = cm.media_id AND cm_asset.business_id = cm.business_id
             WHERE c.business_id = :business_id AND c.is_active = 1
             ORDER BY c.sort_order ASC, c.name ASC, c.id ASC'
        );
        $categoriesQuery->execute(['business_id' => $businessId]);
        $categories = array_map(static fn (array $row): array => [
            'id' => (string) $row['public_id'],
            'name' => (string) $row['name'],
            'parent_id' => $row['parent_public_id'] === null ? null : (string) $row['parent_public_id'],
            'image_url' => $row['image_public_id'] === null ? null : '/api/v1/storefront/media/' . (string) $row['image_public_id'],
        ], $categoriesQuery->fetchAll(PDO::FETCH_ASSOC));

        $productsQuery = $this->connection->prepare(
            'SELECT p.id, p.public_id, p.name, p.product_type, p.base_price_amount,
                    p.tax_rate_bps, c.public_id AS category_id, pm_asset.public_id AS image_public_id
             FROM pos_products p
             LEFT JOIN pos_categories c
               ON c.id = p.category_id AND c.business_id = p.business_id AND c.is_active = 1
             LEFT JOIN pos_product_media pm ON pm.business_id = p.business_id AND pm.product_id = p.id
             LEFT JOIN pos_media_assets pm_asset ON pm_asset.id = pm.media_id AND pm_asset.business_id = pm.business_id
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
                'image_url' => $row['image_public_id'] === null ? null : '/api/v1/storefront/media/' . (string) $row['image_public_id'],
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


    /**
     * Public image access is limited to assets explicitly attached to an active
     * product/category in the business resolved from the verified storefront Host.
     */
    public function media(Request $request, array $parameters): Response
    {
        $host = $this->normalizeHost($request->header('host') ?? '');
        if ($host === '') {
            throw new HttpException(400, 'storefront_host_invalid', 'درخواست دامنه معتبر ندارد.');
        }
        $mediaId = (string) ($parameters['mediaPublicId'] ?? '');
        if (!preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i', $mediaId)) {
            throw new HttpException(404, 'storefront_media_not_found', 'تصویر پیدا نشد.');
        }
        $query = $this->connection->prepare(
            'SELECT m.storage_key, m.mime_type, m.byte_size
             FROM pos_storefronts s
             INNER JOIN pos_branches b
               ON b.id = s.branch_id AND b.business_id = s.business_id AND b.is_active = 1
             INNER JOIN pos_media_assets m ON m.business_id = s.business_id AND m.public_id = :media_id
             WHERE s.custom_domain = :domain AND s.domain_verified_at IS NOT NULL AND s.is_enabled = 1
               AND (
                 EXISTS (
                   SELECT 1 FROM pos_product_media pm
                   INNER JOIN pos_products p ON p.business_id = pm.business_id AND p.id = pm.product_id
                   WHERE pm.business_id = s.business_id AND pm.media_id = m.id
                     AND p.is_active = 1 AND p.archived_at IS NULL
                 )
                 OR EXISTS (
                   SELECT 1 FROM pos_category_media cm
                   INNER JOIN pos_categories c ON c.business_id = cm.business_id AND c.id = cm.category_id
                   WHERE cm.business_id = s.business_id AND cm.media_id = m.id AND c.is_active = 1
                 )
               )
             LIMIT 1'
        );
        $query->execute(['media_id' => $mediaId, 'domain' => $host]);
        $asset = $query->fetch(PDO::FETCH_ASSOC);
        if ($asset === false) {
            throw new HttpException(404, 'storefront_media_not_found', 'تصویر پیدا نشد.');
        }
        $contents = $this->storage->read((string) $asset['storage_key']);
        if (strlen($contents) !== (int) $asset['byte_size']) {
            throw new HttpException(404, 'storefront_media_not_found', 'تصویر پیدا نشد.');
        }
        return new Response(200, $contents, [
            'Content-Type' => (string) $asset['mime_type'],
            'Content-Length' => (string) strlen($contents),
            'Content-Disposition' => 'inline',
            'Cache-Control' => 'public, max-age=86400, immutable',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
        ]);
    }


    /**
     * Resolve a guest order only through a high-entropy bearer token and the
     * verified storefront host. Contact details and delivery address are never
     * returned to the browser.
     */
    public function trackOrder(Request $request): Response
    {
        $host = $this->normalizeHost($request->header('host') ?? '');
        if ($host === '') {
            throw new HttpException(400, 'storefront_host_invalid', 'درخواست دامنه معتبر ندارد.');
        }

        $storefrontQuery = $this->connection->prepare(
            'SELECT s.business_id, s.branch_id, b.public_id AS branch_public_id,
                    bs.public_id AS business_public_id
             FROM pos_storefronts s
             INNER JOIN pos_branches b
               ON b.id = s.branch_id AND b.business_id = s.business_id AND b.is_active = 1
             INNER JOIN pos_businesses bs ON bs.id = s.business_id
             WHERE s.custom_domain = :domain
               AND s.domain_verified_at IS NOT NULL AND s.is_enabled = 1
             LIMIT 1'
        );
        $storefrontQuery->execute(['domain' => $host]);
        $storefront = $storefrontQuery->fetch(PDO::FETCH_ASSOC);
        if (!is_array($storefront)) {
            throw new HttpException(404, 'storefront_not_found', 'فروشگاه فعالی برای این دامنه پیدا نشد.');
        }

        $remoteIp = $request->attribute('remote_ip');
        $this->rateLimiter->consume(
            new BusinessScope(
                (int) $storefront['business_id'],
                (string) $storefront['business_public_id'],
                (int) $storefront['branch_id'],
                (string) $storefront['branch_public_id'],
            ),
            is_string($remoteIp) ? $remoteIp : '',
            'track',
        );

        $token = $request->header('x-storefront-tracking-token') ?? '';
        if (strlen($token) !== 43 || !preg_match('/^[A-Za-z0-9_-]{43}$/', $token)) {
            throw new HttpException(404, 'guest_order_not_found', 'سفارشی با این کد رهگیری پیدا نشد.');
        }

        $orderQuery = $this->connection->prepare(
            'SELECT o.public_id, o.order_number, o.order_status, o.payment_status,
                    o.currency_code, o.subtotal_amount, o.tax_amount, o.delivery_fee_amount,
                    o.total_amount, o.created_at, o.accepted_at,
                    f.method AS fulfillment_method, f.status AS fulfillment_status,
                    a.expires_at
             FROM pos_storefront_guest_order_access a
             INNER JOIN pos_orders o
               ON o.id = a.order_id AND o.business_id = a.business_id AND o.branch_id = a.branch_id
             LEFT JOIN pos_order_fulfillments f
               ON f.order_id = o.id AND f.business_id = o.business_id AND f.branch_id = o.branch_id
             WHERE a.business_id = :business_id AND a.branch_id = :branch_id
               AND a.tracking_token_hash = :token_hash
               AND a.revoked_at IS NULL AND a.expires_at > UTC_TIMESTAMP(3)
               AND o.source_channel = 'storefront'
             LIMIT 1'
        );
        $orderQuery->execute([
            'business_id' => (int) $storefront['business_id'],
            'branch_id' => (int) $storefront['branch_id'],
            'token_hash' => hash('sha256', $token),
        ]);
        $order = $orderQuery->fetch(PDO::FETCH_ASSOC);
        if (!is_array($order)) {
            throw new HttpException(404, 'guest_order_not_found', 'سفارشی با این کد رهگیری پیدا نشد.');
        }

        $itemsQuery = $this->connection->prepare(
            'SELECT product_name_snapshot, variant_name_snapshot, quantity, line_total_amount
             FROM pos_order_items
             WHERE business_id = :business_id AND branch_id = :branch_id
               AND order_id = (
                   SELECT id FROM pos_orders
                   WHERE business_id = :business_id AND branch_id = :branch_id
                     AND public_id = :order_public_id LIMIT 1
               )
             ORDER BY id ASC'
        );
        $itemsQuery->execute([
            'business_id' => (int) $storefront['business_id'],
            'branch_id' => (int) $storefront['branch_id'],
            'order_public_id' => (string) $order['public_id'],
        ]);

        return Response::success([
            'order' => [
                'id' => (string) $order['public_id'],
                'order_number' => (int) $order['order_number'],
                'order_status' => (string) $order['order_status'],
                'payment_status' => (string) $order['payment_status'],
                'currency_code' => (string) $order['currency_code'],
                'subtotal_amount' => (int) $order['subtotal_amount'],
                'tax_amount' => (int) $order['tax_amount'],
                'delivery_fee_amount' => (int) $order['delivery_fee_amount'],
                'total_amount' => (int) $order['total_amount'],
                'fulfillment_method' => $order['fulfillment_method'] === null ? null : (string) $order['fulfillment_method'],
                'fulfillment_status' => $order['fulfillment_status'] === null ? null : (string) $order['fulfillment_status'],
                'created_at' => (string) $order['created_at'],
                'accepted_at' => $order['accepted_at'] === null ? null : (string) $order['accepted_at'],
                'items' => array_map(static fn (array $item): array => [
                    'name' => (string) $item['product_name_snapshot'],
                    'variant_name' => $item['variant_name_snapshot'] === null ? null : (string) $item['variant_name_snapshot'],
                    'quantity' => (string) $item['quantity'],
                    'line_total_amount' => (int) $item['line_total_amount'],
                ], $itemsQuery->fetchAll(PDO::FETCH_ASSOC)),
                'tracking_expires_at' => (string) $order['expires_at'],
            ],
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
