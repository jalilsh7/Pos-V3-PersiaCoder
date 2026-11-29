<?php
declare(strict_types=1);

namespace PersiaCoder\PosV3\Storefront;

use PDO;
use PDOException;
use PersiaCoder\PosV3\Auth\BusinessScope;
use PersiaCoder\PosV3\Http\HttpException;

final readonly class StorefrontSettingsService
{
    public function __construct(private PDO $connection) {}

    public function show(BusinessScope $scope): array
    {
        $branches = $this->connection->prepare(
            'SELECT public_id AS id, code, name, timezone, is_active
             FROM pos_branches WHERE business_id = :business_id ORDER BY name, code'
        );
        $branches->execute(['business_id' => $scope->businessId]);

        $statement = $this->connection->prepare(
            'SELECT b.public_id AS branch_id, b.name AS branch_name, s.custom_domain,
                    s.domain_verified_at, s.is_enabled
             FROM pos_storefronts s
             INNER JOIN pos_branches b ON b.id = s.branch_id AND b.business_id = s.business_id
             WHERE s.business_id = :business_id LIMIT 1'
        );
        $statement->execute(['business_id' => $scope->businessId]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);

        return [
            'branches' => array_map(static fn (array $branch): array => [
                'id' => (string) $branch['id'],
                'code' => (string) $branch['code'],
                'name' => (string) $branch['name'],
                'timezone' => $branch['timezone'] === null ? null : (string) $branch['timezone'],
                'is_active' => (int) $branch['is_active'] === 1,
            ], $branches->fetchAll(PDO::FETCH_ASSOC)),
            'storefront' => $row === false ? null : [
                'branch_id' => (string) $row['branch_id'],
                'branch_name' => (string) $row['branch_name'],
                'custom_domain' => $row['custom_domain'] === null ? null : (string) $row['custom_domain'],
                'domain_verified_at' => $row['domain_verified_at'] === null ? null : (string) $row['domain_verified_at'],
                'is_enabled' => (int) $row['is_enabled'] === 1,
            ],
        ];
    }

    public function save(BusinessScope $scope, string $branchPublicId, string $domain): array
    {
        $branchPublicId = strtolower(trim($branchPublicId));
        if (!self::isUuid($branchPublicId)) {
            throw new HttpException(422, 'storefront_branch_invalid', 'یک شعبه معتبر انتخاب کنید.');
        }
        $domain = self::normalizeDomain($domain);

        $branch = $this->connection->prepare(
            'SELECT id FROM pos_branches
             WHERE business_id = :business_id AND public_id = :public_id AND is_active = 1 LIMIT 1'
        );
        $branch->execute(['business_id' => $scope->businessId, 'public_id' => $branchPublicId]);
        $branchId = $branch->fetchColumn();
        if ($branchId === false) {
            throw new HttpException(422, 'storefront_branch_unavailable', 'شعبه انتخاب‌شده فعال نیست یا متعلق به این کسب‌وکار نیست.');
        }

        $token = bin2hex(random_bytes(24));
        $tokenHash = hash('sha256', $token);
        try {
            $this->connection->beginTransaction();
            $existing = $this->connection->prepare(
                'SELECT id FROM pos_storefronts WHERE business_id = :business_id LIMIT 1 FOR UPDATE'
            );
            $existing->execute(['business_id' => $scope->businessId]);
            $existingId = $existing->fetchColumn();
            if ($existingId !== false) {
                $statement = $this->connection->prepare(
                    'UPDATE pos_storefronts
                     SET branch_id = :branch_id, custom_domain = :domain,
                         domain_verification_token_hash = :token_hash,
                         domain_verification_requested_at = UTC_TIMESTAMP(3),
                         domain_verified_at = NULL, is_enabled = 0, checkout_enabled = 0
                     WHERE id = :id AND business_id = :business_id'
                );
                $statement->execute([
                    'branch_id' => (int) $branchId,
                    'domain' => $domain,
                    'token_hash' => $tokenHash,
                    'id' => (int) $existingId,
                    'business_id' => $scope->businessId,
                ]);
            } else {
                $statement = $this->connection->prepare(
                    'INSERT INTO pos_storefronts
                        (business_id, branch_id, custom_domain, domain_verification_token_hash,
                         domain_verification_requested_at, domain_verified_at, is_enabled)
                     VALUES (:business_id, :branch_id, :domain, :token_hash, UTC_TIMESTAMP(3), NULL, 0)'
                );
                $statement->execute([
                    'business_id' => $scope->businessId,
                    'branch_id' => (int) $branchId,
                    'domain' => $domain,
                    'token_hash' => $tokenHash,
                ]);
            }
            $this->connection->commit();
        } catch (PDOException $exception) {
            if ($this->connection->inTransaction()) $this->connection->rollBack();
            if ((string) $exception->getCode() === '23000') {
                throw new HttpException(409, 'storefront_domain_in_use', 'این دامنه قبلاً برای فروشگاه دیگری ثبت شده است.');
            }
            throw $exception;
        } catch (\Throwable $exception) {
            if ($this->connection->inTransaction()) $this->connection->rollBack();
            throw $exception;
        }

        return [
            'custom_domain' => $domain,
            'branch_id' => $branchPublicId,
            'verification_record' => '_persiacoder-verification.' . $domain,
            'verification_value' => 'persiacoder-verification=' . $token,
            'domain_verified_at' => null,
            'is_enabled' => false,
        ];
    }

    public function verify(BusinessScope $scope): array
    {
        $statement = $this->connection->prepare(
            'SELECT custom_domain, domain_verification_token_hash, domain_verified_at
             FROM pos_storefronts WHERE business_id = :business_id LIMIT 1'
        );
        $statement->execute(['business_id' => $scope->businessId]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        if ($row === false || !is_string($row['custom_domain'])) {
            throw new HttpException(404, 'storefront_domain_missing', 'ابتدا دامنه فروشگاه را ثبت کنید.');
        }
        if ($row['domain_verified_at'] !== null) {
            return ['verified' => true, 'custom_domain' => (string) $row['custom_domain']];
        }

        $recordName = '_persiacoder-verification.' . (string) $row['custom_domain'];
        $records = @dns_get_record($recordName, DNS_TXT);
        $verified = false;
        if (is_array($records)) {
            foreach ($records as $record) {
                $value = $record['txt'] ?? null;
                if (is_string($value) && str_starts_with($value, 'persiacoder-verification=')) {
                    $candidate = substr($value, strlen('persiacoder-verification='));
                    if (hash_equals((string) $row['domain_verification_token_hash'], hash('sha256', $candidate))) {
                        $verified = true;
                        break;
                    }
                }
            }
        }
        if (!$verified) {
            throw new HttpException(422, 'storefront_domain_not_verified', 'رکورد DNS هنوز پیدا نشد یا مقدار آن صحیح نیست. پس از ثبت رکورد، دوباره بررسی کنید.');
        }

        // Bind verification to the exact challenge that was checked. If settings were
        // rotated while DNS was being queried, the stale token must not verify the new domain.
        $update = $this->connection->prepare(
            'UPDATE pos_storefronts
             SET domain_verified_at = UTC_TIMESTAMP(3)
             WHERE business_id = :business_id
               AND custom_domain = :custom_domain
               AND domain_verification_token_hash = :token_hash
               AND domain_verified_at IS NULL'
        );
        $update->execute([
            'business_id' => $scope->businessId,
            'custom_domain' => (string) $row['custom_domain'],
            'token_hash' => (string) $row['domain_verification_token_hash'],
        ]);
        if ($update->rowCount() !== 1) {
            throw new HttpException(409, 'storefront_domain_challenge_changed', 'تنظیمات دامنه هنگام بررسی تغییر کرده است. صفحه را تازه‌سازی و دوباره تلاش کنید.');
        }
        return ['verified' => true, 'custom_domain' => (string) $row['custom_domain']];
    }

    private static function normalizeDomain(string $domain): string
    {
        $domain = strtolower(rtrim(trim($domain), '.'));
        if ($domain === '' || strlen($domain) > 253 || str_contains($domain, '://')
            || str_contains($domain, '/') || str_contains($domain, ':')
            || filter_var($domain, FILTER_VALIDATE_IP) !== false) {
            throw new HttpException(422, 'storefront_domain_invalid', 'دامنه را بدون https و بدون مسیر وارد کنید؛ مانند shop.example.com.');
        }
        $labels = explode('.', $domain);
        if (count($labels) < 2) {
            throw new HttpException(422, 'storefront_domain_invalid', 'دامنه باید شامل نام میزبان و پسوند معتبر باشد.');
        }
        foreach ($labels as $label) {
            if ($label === '' || strlen($label) > 63 || !preg_match('/^[a-z0-9](?:[a-z0-9-]*[a-z0-9])?$/', $label)) {
                throw new HttpException(422, 'storefront_domain_invalid', 'ساختار دامنه معتبر نیست. دامنه‌های بین‌المللی باید به قالب Punycode وارد شوند.');
            }
        }
        return $domain;
    }

    private static function isUuid(string $value): bool
    {
        return preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i', $value) === 1;
    }
}
