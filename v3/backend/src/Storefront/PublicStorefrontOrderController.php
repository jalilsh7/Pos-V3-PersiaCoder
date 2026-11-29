<?php
declare(strict_types=1);

namespace PersiaCoder\PosV3\Storefront;

use PDO;
use PersiaCoder\PosV3\Auth\BusinessScope;
use PersiaCoder\PosV3\Http\HttpException;
use PersiaCoder\PosV3\Http\Request;
use PersiaCoder\PosV3\Http\Response;
use PersiaCoder\PosV3\Orders\OrderService;

/**
 * Public guest checkout. Tenant and branch are derived only from a verified
 * storefront Host mapping; the client cannot choose either identifier.
 */
final readonly class PublicStorefrontOrderController
{
    private StorefrontRateLimiter $rateLimiter;

    public function __construct(
        private PDO $connection,
        private OrderService $orders,
        private BusinessHoursService $businessHours,
        string $applicationKey,
    ) {
        $this->rateLimiter = new StorefrontRateLimiter($this->connection, $applicationKey);
    }

    public function create(Request $request): Response
    {
        if ($request->attribute('is_https') !== true) {
            throw new HttpException(403, 'https_required', 'ثبت سفارش اینترنتی فقط از طریق اتصال امن HTTPS امکان‌پذیر است.');
        }

        $host = strtolower(trim($request->header('host') ?? ''));
        if ($host === '' || strlen($host) > 260 || str_contains($host, ',')
            || str_contains($host, '/') || str_contains($host, '@')) {
            throw new HttpException(400, 'storefront_host_invalid', 'درخواست دامنه معتبر ندارد.');
        }
        if (substr_count($host, ':') === 1) {
            [$host, $port] = explode(':', $host, 2);
            if ($port === '' || !ctype_digit($port) || (int) $port !== 443) {
                throw new HttpException(400, 'storefront_host_invalid', 'درخواست دامنه معتبر ندارد.');
            }
        } elseif (str_contains($host, ':')) {
            throw new HttpException(400, 'storefront_host_invalid', 'درخواست دامنه معتبر ندارد.');
        }
        $host = rtrim($host, '.');
        $labels = explode('.', $host);
        if (filter_var($host, FILTER_VALIDATE_IP) !== false || strlen($host) > 253 || count($labels) < 2) {
            throw new HttpException(400, 'storefront_host_invalid', 'درخواست دامنه معتبر ندارد.');
        }
        foreach ($labels as $label) {
            if ($label === '' || strlen($label) > 63
                || !preg_match('/^[a-z0-9](?:[a-z0-9-]*[a-z0-9])?$/', $label)) {
                throw new HttpException(400, 'storefront_host_invalid', 'درخواست دامنه معتبر ندارد.');
            }
        }

        $statement = $this->connection->prepare(
            'SELECT s.business_id, s.branch_id, b.public_id AS branch_public_id,
                    bs.public_id AS business_public_id
             FROM pos_storefronts s
             INNER JOIN pos_branches b
               ON b.id = s.branch_id AND b.business_id = s.business_id AND b.is_active = 1
             INNER JOIN pos_businesses bs ON bs.id = s.business_id
             WHERE s.custom_domain = :domain
               AND s.domain_verified_at IS NOT NULL AND s.is_enabled = 1
               AND s.checkout_enabled = 1
             LIMIT 1'
        );
        $statement->execute(['domain' => $host]);
        $storefront = $statement->fetch(PDO::FETCH_ASSOC);
        if (!is_array($storefront)) {
            throw new HttpException(404, 'storefront_not_found', 'فروشگاه فعالی برای این دامنه پیدا نشد.');
        }

        $idempotencyKey = $request->header('idempotency-key') ?? '';
        if (!preg_match('/^[A-Za-z0-9._~-]{32,128}$/', $idempotencyKey)) {
            throw new HttpException(400, 'idempotency_key_invalid', 'برای ثبت سفارش، کلید یکتای تصادفی معتبر لازم است.');
        }

        $scope = new BusinessScope(
            (int) $storefront['business_id'],
            (string) $storefront['business_public_id'],
            (int) $storefront['branch_id'],
            (string) $storefront['branch_public_id'],
        );
        if (!$this->businessHours->isOpen($scope, 'storefront')) {
            throw new HttpException(409, 'storefront_closed', 'در حال حاضر امکان ثبت سفارش اینترنتی برای این شعبه فعال نیست.');
        }

        $remoteIp = $request->attribute('remote_ip');
        $remoteIp = is_string($remoteIp) ? $remoteIp : '';
        $this->rateLimiter->consume($scope, $remoteIp, 'order');

        $contentType = strtolower(trim($request->header('content-type') ?? ''));
        if (!preg_match('/^application\/json(?:\s*;|$)/', $contentType)) {
            throw new HttpException(415, 'unsupported_media_type', 'Content-Type must be application/json.');
        }
        $payload = $request->json();
        // Public clients may never choose a privileged or alternate order channel.
        $payload['source_channel'] = 'storefront';

        $result = $this->orders->create(
            null,
            $scope,
            $payload,
            $idempotencyKey,
            $request->requestId,
            $remoteIp,
        );

        return Response::json($result['body'], $result['status'])
            ->withHeader('Idempotency-Replayed', $result['replayed'] ? 'true' : 'false');
    }
}
