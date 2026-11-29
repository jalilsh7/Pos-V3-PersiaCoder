<?php
declare(strict_types=1);

namespace PersiaCoder\PosV3\Storefront;

use PDO;
use PersiaCoder\PosV3\Http\HttpException;

/**
 * Issues private bearer credentials for guest order tracking.
 * Only a SHA-256 digest is persisted; the raw token is returned once.
 */
final readonly class GuestOrderAccessService
{
    private const TOKEN_BYTES = 32;
    private const TOKEN_TTL_DAYS = 30;

    public function __construct(private PDO $connection) {}

    /** @return array{tracking_token:string,expires_at:string} */
    public function issue(
        int $businessId,
        int $branchId,
        int $orderId,
        string $recipientName,
        string $recipientPhone,
    ): array {
        if ($businessId < 1 || $branchId < 1 || $orderId < 1) {
            throw new \InvalidArgumentException('Guest order access scope is invalid.');
        }
        $recipientName = trim($recipientName);
        $recipientPhone = trim($recipientPhone);
        $recipientNameLength = preg_match_all('/./us', $recipientName);
        if ($recipientName === '' || $recipientNameLength === false || $recipientNameLength > 160
            || strlen($recipientName) > 640
            || !preg_match('/^[0-9+(). -]{7,32}$/', $recipientPhone)) {
            throw new HttpException(422, 'guest_contact_invalid', 'اطلاعات تماس سفارش مهمان معتبر نیست.');
        }

        $token = rtrim(strtr(base64_encode(random_bytes(self::TOKEN_BYTES)), '+/', '-_'), '=');
        $tokenHash = hash('sha256', $token);
        $expiresAt = gmdate('Y-m-d H:i:s', time() + self::TOKEN_TTL_DAYS * 86400);

        $statement = $this->connection->prepare(
            'INSERT INTO pos_storefront_guest_order_access
                (business_id, branch_id, order_id, recipient_name_snapshot,
                 recipient_phone_snapshot, tracking_token_hash, expires_at)
             VALUES
                (:business_id, :branch_id, :order_id, :recipient_name,
                 :recipient_phone, :token_hash, :expires_at)'
        );
        $statement->execute([
            'business_id' => $businessId,
            'branch_id' => $branchId,
            'order_id' => $orderId,
            'recipient_name' => $recipientName,
            'recipient_phone' => $recipientPhone,
            'token_hash' => $tokenHash,
            'expires_at' => $expiresAt,
        ]);

        return ['tracking_token' => $token, 'expires_at' => $expiresAt . ' UTC'];
    }

    /** @return array<string,mixed>|null */
    public function findActiveByToken(int $businessId, int $branchId, string $token): ?array
    {
        if ($businessId < 1 || $branchId < 1
            || strlen($token) !== 43 || !preg_match('/^[A-Za-z0-9_-]{43}$/', $token)) {
            return null;
        }
        $statement = $this->connection->prepare(
            'SELECT business_id, branch_id, order_id, recipient_name_snapshot,
                    recipient_phone_snapshot, expires_at
             FROM pos_storefront_guest_order_access
             WHERE business_id = :business_id AND branch_id = :branch_id
               AND tracking_token_hash = :token_hash
               AND revoked_at IS NULL AND expires_at > UTC_TIMESTAMP(3)
             LIMIT 1'
        );
        $statement->execute([
            'business_id' => $businessId,
            'branch_id' => $branchId,
            'token_hash' => hash('sha256', $token),
        ]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }
}
