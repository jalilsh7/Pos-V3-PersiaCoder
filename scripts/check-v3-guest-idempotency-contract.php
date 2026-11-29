<?php
declare(strict_types=1);

$service = file_get_contents(__DIR__ . '/../v3/backend/src/Security/IdempotencyService.php');
$repository = file_get_contents(__DIR__ . '/../v3/backend/src/Infrastructure/Database/IdempotencyRepository.php');
$orderService = file_get_contents(__DIR__ . '/../v3/backend/src/Orders/OrderService.php');
$orderRepository = file_get_contents(__DIR__ . '/../v3/backend/src/Infrastructure/Database/OrderRepository.php');
$migration = file_get_contents(__DIR__ . '/../database/v3/migrations/027_guest-idempotency-scope.sql');

$assert = static function (bool $condition, string $message): void {
    if (!$condition) {
        fwrite(STDERR, $message . PHP_EOL);
        exit(1);
    }
};

$guestScope = <<<'CODE'
hash('sha256', 'guest:' . $scope->businessId . ':' . ($scope->branchId ?? 0))
CODE;
$actorScope = <<<'CODE'
hash('sha256', $actorUserId . ':' . $scope->businessId . ':' . ($scope->branchId ?? 0))
CODE;
$keyHash = <<<'CODE'
hash('sha256', $idempotencyKey)
CODE;
$guestChannelGuard = <<<'CODE'
$actor === null && $sourceChannel !== 'storefront'
CODE;

$assert(str_contains($service, '?int $actorUserId'), 'Idempotency service must explicitly support an optional actor.');
$assert(str_contains($service, '$actorUserId !== null && $actorUserId < 1'), 'A nullable actor must not be rejected by numeric validation.');
$assert(str_contains($service, $guestScope), 'Guest idempotency scope must be isolated by business and branch.');
$assert(str_contains($service, $actorScope), 'Authenticated idempotency scope must preserve actor isolation.');
$assert(str_contains($service, $keyHash), 'Raw idempotency keys must not be persisted.');
$assert(str_contains($repository, '?int $actorUserId'), 'Idempotency repository must accept a nullable actor.');
$assert(str_contains($repository, '(actor_user_id, business_id, branch_id, scope_hash'), 'Idempotency insert must persist nullable actor and tenant scope.');
$assert(str_contains($migration, 'DROP INDEX uq_idempotency_scope_key'), 'Migration must replace actor-dependent unique index.');
$assert(str_contains($migration, 'MODIFY COLUMN actor_user_id BIGINT UNSIGNED NULL'), 'Migration must allow anonymous idempotency records.');
$assert(str_contains($migration, 'UNIQUE KEY uq_idempotency_scope_key (business_id, scope_hash, endpoint_code, key_hash)'), 'New unique key must enforce tenant-scoped idempotency without relying on nullable columns.');

$createStart = strpos($orderService, 'public function create(');
$createEnd = strpos($orderService, 'public function transition(', $createStart === false ? 0 : $createStart);
$createMethod = $createStart === false || $createEnd === false ? '' : substr($orderService, $createStart, $createEnd - $createStart);
$assert(str_contains($createMethod, '?AuthenticatedPrincipal $actor'), 'Shared order creation must accept a nullable principal.');
$assert(str_contains($createMethod, 'branch_context_required'), 'Order creation must require an explicit branch scope.');
$assert(str_contains($createMethod, 'guest_customer_link_forbidden'), 'Guest payloads must not attach an arbitrary existing customer.');
$assert(str_contains($createMethod, $guestChannelGuard), 'Anonymous order creation must be restricted to storefront channel.');
$assert(str_contains($createMethod, '$actor?->userId'), 'Guest order idempotency/audit must use a nullable actor ID.');
$assert(!str_contains($createMethod, '$actor->userId'), 'Guest order creation must not dereference a nullable actor.');
$assert(str_contains($orderRepository, '?int $actorUserId'), 'Order repository actor references must be nullable for guest orders.');

echo "V3 guest idempotency contract checks passed.\n";
