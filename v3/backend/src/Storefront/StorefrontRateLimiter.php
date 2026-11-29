<?php
declare(strict_types=1);

namespace PersiaCoder\\PosV3\\Storefront;

use PDO;
use PersiaCoder\\PosV3\\Auth\\BusinessScope;
use PersiaCoder\\PosV3\\Http\\HttpException;
use PersiaCoder\\PosV3\\Infrastructure\\Database\\TransactionManager;

/**
 * Database-backed abuse limiter for public storefront mutations.
 *
 * Call before starting the business operation's transaction. The caller must
 * pass REMOTE_ADDR from the web server; forwarded headers are intentionally
 * not accepted here. Identifier values are HMACed and never stored in cleartext.
 */
final readonly class StorefrontRateLimiter
{
    private const MAX_ATTEMPTS = 8;
    private const WINDOW_SECONDS = 60;
    private const BLOCK_SECONDS = 300;

    private TransactionManager $transactions;

    public function __construct(
        private PDO $connection,
        private string $applicationKey,
    ) {
        if (strlen($this->applicationKey) < 32) {
            throw new \\InvalidArgumentException('Application key must contain at least 32 bytes.');
        }
        $this->transactions = new TransactionManager($this->connection);
    }

    public function consume(BusinessScope $scope, string $remoteIp, string $purpose): void
    {
        if ($scope->businessId < 1 || $scope->branchId === null || $scope->branchId < 1) {
            throw new HttpException(400, 'branch_context_required', 'A branch context is required.');
        }
        if (!filter_var($remoteIp, FILTER_VALIDATE_IP)) {
            throw new HttpException(400, 'client_address_unavailable', 'The client network address is unavailable.');
        }
        if (!preg_match('/^[a-z][a-z0-9_.-]{1,39}$/', $purpose)) {
            throw new \\InvalidArgumentException('The storefront rate-limit purpose is invalid.');
        }

        $identifierHash = hash_hmac(
            'sha256',
            'storefront-ip' . "\\0" . $purpose . "\\0" . $remoteIp,
            $this->applicationKey,
        );

        $this->transactions->run(function (PDO $connection) use ($scope, $purpose, $identifierHash): void {
            $insert = $connection->prepare(
                'INSERT IGNORE INTO pos_storefront_rate_limits
                    (business_id, branch_id, purpose_code, identifier_hash, window_started_at, attempt_count)
                 VALUES (:business_id, :branch_id, :purpose, :identifier_hash, UTC_TIMESTAMP(3), 0)'
            );
            $insert->execute([
                'business_id' => $scope->businessId,
                'branch_id' => $scope->branchId,
                'purpose' => $purpose,
                'identifier_hash' => $identifierHash,
            ]);

            $select = $connection->prepare(
                'SELECT window_started_at, attempt_count, blocked_until
                 FROM pos_storefront_rate_limits
                 WHERE business_id = :business_id AND branch_id = :branch_id
                   AND purpose_code = :purpose AND identifier_hash = :identifier_hash
                 LIMIT 1 FOR UPDATE'
            );
            $select->execute([
                'business_id' => $scope->businessId,
                'branch_id' => $scope->branchId,
                'purpose' => $purpose,
                'identifier_hash' => $identifierHash,
            ]);
            $row = $select->fetch(PDO::FETCH_ASSOC);
            if (!is_array($row)) {
                throw new \\RuntimeException('Storefront rate-limit state could not be locked.');
            }

            $blockedUntil = $row['blocked_until'];
            if (is_string($blockedUntil) && $blockedUntil !== ''
                && strtotime($blockedUntil . ' UTC') > time()) {
                throw new HttpException(429, 'storefront_rate_limited', 'درخواست‌های زیادی ثبت شده است؛ کمی بعد دوباره تلاش کنید.');
            }

            $windowExpired = strtotime((string) $row['window_started_at'] . ' UTC')
                <= time() - self::WINDOW_SECONDS;
            $attempts = ($windowExpired ? 0 : (int) $row['attempt_count']) + 1;
            $blocked = $attempts > self::MAX_ATTEMPTS;

            $update = $connection->prepare(
                'UPDATE pos_storefront_rate_limits
                 SET window_started_at = IF(:reset_window = 1, UTC_TIMESTAMP(3), window_started_at),
                     attempt_count = :attempt_count,
                     blocked_until = CASE
                       WHEN :blocked = 1 THEN DATE_ADD(UTC_TIMESTAMP(3), INTERVAL 5 MINUTE)
                       WHEN :reset_block = 1 THEN NULL
                       ELSE blocked_until
                     END
                 WHERE business_id = :business_id AND branch_id = :branch_id
                   AND purpose_code = :purpose AND identifier_hash = :identifier_hash'
            );
            $update->execute([
                'reset_window' => $windowExpired ? 1 : 0,
                'attempt_count' => $attempts,
                'blocked' => $blocked ? 1 : 0,
                'reset_block' => $windowExpired ? 1 : 0,
                'business_id' => $scope->businessId,
                'branch_id' => $scope->branchId,
                'purpose' => $purpose,
                'identifier_hash' => $identifierHash,
            ]);

            if ($blocked) {
                throw new HttpException(429, 'storefront_rate_limited', 'درخواست‌های زیادی ثبت شده است؛ کمی بعد دوباره تلاش کنید.');
            }
        });
    }
}
