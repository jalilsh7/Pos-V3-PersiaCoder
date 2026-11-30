<?php
declare(strict_types=1);

use PersiaCoder\PosV3\Auth\AuthenticatedPrincipal;
use PersiaCoder\PosV3\Auth\BusinessScope;
use PersiaCoder\PosV3\Auth\PermissionService;
use PersiaCoder\PosV3\Auth\BusinessScopeResolver;
use PersiaCoder\PosV3\Finance\OrderPaymentService;
use PersiaCoder\PosV3\Http\HttpException;
use PersiaCoder\PosV3\Http\Request;
use PersiaCoder\PosV3\Security\PermissionMiddleware;
use PersiaCoder\PosV3\Infrastructure\Database\PermissionRepository;

$root = dirname(__DIR__);
require_once $root . '/database/v3/bin/bootstrap.php';
spl_autoload_register(static function (string $class) use ($root): void {
    $prefix = "PersiaCoder\\PosV3\\";
    if (!str_starts_with($class, $prefix)) return;
    $file = $root . '/v3/backend/src/' . str_replace('\\', DIRECTORY_SEPARATOR, substr($class, strlen($prefix))) . '.php';
    if (is_file($file)) require $file;
});

$pdo = PosV3DatabaseTools::connect();
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};
$uuid = static fn (): string => sprintf(
    '%04x%04x-%04x-%04x-%04x-%04x%04x%04x',
    random_int(0, 0xffff), random_int(0, 0xffff), random_int(0, 0xffff),
    random_int(0, 0x0fff) | 0x4000, random_int(0, 0x3fff) | 0x8000,
    random_int(0, 0xffff), random_int(0, 0xffff), random_int(0, 0xffff),
);
$prefix = 'ci-pay-' . bin2hex(random_bytes(5));
$businessPublicId = $uuid();
$branchPublicId = $uuid();
$userPublicId = $uuid();
$registerPublicId = $uuid();
$sessionPublicId = $uuid();
$orderPublicId = $uuid();

$insert = $pdo->prepare(
    'INSERT INTO pos_businesses (public_id, code, name) VALUES (:public_id, :code, :name)'
);
$insert->execute([
    'public_id' => $businessPublicId,
    'code' => $prefix,
    'name' => 'CI Payment Business',
]);
$businessId = (int) $pdo->lastInsertId();

$insert = $pdo->prepare(
    'INSERT INTO pos_branches (public_id, business_id, code, name)
     VALUES (:public_id, :business_id, :code, :name)'
);
$insert->execute([
    'public_id' => $branchPublicId,
    'business_id' => $businessId,
    'code' => $prefix . '-branch',
    'name' => 'CI Payment Branch',
]);
$branchId = (int) $pdo->lastInsertId();

$insert = $pdo->prepare(
    'INSERT INTO app_users (public_id, username, password_hash, display_name, is_active, must_change_password)
     VALUES (:public_id, :username, :password_hash, :display_name, 1, 0)'
);
$insert->execute([
    'public_id' => $userPublicId,
    'username' => $prefix,
    'password_hash' => password_hash(bin2hex(random_bytes(24)), PASSWORD_DEFAULT),
    'display_name' => 'CI Payment Manager',
]);
$userId = (int) $pdo->lastInsertId();

$roleId = $pdo->query("SELECT id FROM app_roles WHERE code = 'manager' AND is_active = 1")->fetchColumn();
if ($roleId === false) throw new RuntimeException('The manager role is missing after migrations.');
$pdo->prepare(
    'INSERT INTO app_user_business_roles (user_id, business_id, role_id)
     VALUES (:user_id, :business_id, :role_id)'
)->execute(['user_id' => $userId, 'business_id' => $businessId, 'role_id' => (int) $roleId]);

$insert = $pdo->prepare(
    'INSERT INTO pos_registers (business_id, branch_id, public_id, code, name, is_active)
     VALUES (:business_id, :branch_id, :public_id, :code, :name, 1)'
);
$insert->execute([
    'business_id' => $businessId,
    'branch_id' => $branchId,
    'public_id' => $registerPublicId,
    'code' => $prefix . '-register',
    'name' => 'CI Cash Register',
]);
$registerId = (int) $pdo->lastInsertId();

$insert = $pdo->prepare(
    "INSERT INTO pos_cash_sessions
        (business_id, branch_id, public_id, register_id, opened_by, opening_amount, expected_cash_amount, status)
     VALUES
        (:business_id, :branch_id, :public_id, :register_id, :opened_by, 0, 0, 'open')"
);
$insert->execute([
    'business_id' => $businessId,
    'branch_id' => $branchId,
    'public_id' => $sessionPublicId,
    'register_id' => $registerId,
    'opened_by' => $userId,
]);
$sessionId = (int) $pdo->lastInsertId();

$insert = $pdo->prepare(
    "INSERT INTO pos_orders
        (business_id, branch_id, public_id, order_number, source_channel, order_status, payment_status,
         currency_code, subtotal_amount, discount_amount, tax_amount, delivery_fee_amount, total_amount, created_by)
     VALUES
        (:business_id, :branch_id, :public_id, :order_number, 'pos', 'draft', 'unpaid',
         'IRT', 10000, 0, 0, 0, 10000, :created_by)"
);
$insert->execute([
    'business_id' => $businessId,
    'branch_id' => $branchId,
    'public_id' => $orderPublicId,
    'order_number' => random_int(100000, 999999999),
    'created_by' => $userId,
]);
$orderId = (int) $pdo->lastInsertId();

$scope = new BusinessScope($businessId, $businessPublicId, $branchId, $branchPublicId);

// A branch UUID from one tenant must never resolve under another business UUID.
$otherBusinessPublicId = $uuid();
$pdo->prepare('INSERT INTO pos_businesses (public_id, code, name) VALUES (:public_id, :code, :name)')
    ->execute(['public_id' => $otherBusinessPublicId, 'code' => $prefix . '-other', 'name' => 'CI Other Business']);
$otherBusinessId = (int) $pdo->lastInsertId();
$scopeResolver = new BusinessScopeResolver(new PermissionRepository($pdo));
$crossBusinessBranchRejected = false;
try {
    $scopeResolver->resolve(new Request('GET', '/test', [
        'x-business-id' => $otherBusinessPublicId,
        'x-branch-id' => $branchPublicId,
    ], '', $uuid()), true);
} catch (HttpException $error) {
    $crossBusinessBranchRejected = $error->status === 404 && $error->errorCode === 'branch_not_found';
}
$assert($crossBusinessBranchRejected,
    'A branch belonging to another business must not resolve in the selected business.');
$businessWideBranchRejected = false;
try {
    $scopeResolver->resolve(new Request('GET', '/test', [
        'x-business-id' => $businessPublicId,
        'x-branch-id' => $branchPublicId,
    ], '', $uuid()), false);
} catch (HttpException $error) {
    $businessWideBranchRejected = $error->status === 400 && $error->errorCode === 'branch_context_not_allowed';
}
$assert($businessWideBranchRejected,
    'A branch context must not silently widen or alter a business-wide operation.');
$permissionService = new PermissionService(new PermissionRepository($pdo));

// Exercise the actual RBAC repository/service with seeded roles, not hard-coded route assumptions.
$insertRoleUser = $pdo->prepare(
    'INSERT INTO app_users (public_id, username, password_hash, display_name, is_active, must_change_password)
     VALUES (:public_id, :username, :password_hash, :display_name, 1, 0)'
);
$assignBusinessRole = $pdo->prepare(
    'INSERT INTO app_user_business_roles (user_id, business_id, role_id)
     VALUES (:user_id, :business_id, :role_id)'
);
$roleIdStatement = $pdo->prepare('SELECT id FROM app_roles WHERE code = :code AND is_active = 1');
$createRoleActor = static function (string $roleCode, string $label) use (
    $pdo, $uuid, $prefix, $insertRoleUser, $assignBusinessRole, $roleIdStatement
): AuthenticatedPrincipal {
    $publicId = $uuid();
    $username = $prefix . '-' . $roleCode;
    $insertRoleUser->execute([
        'public_id' => $publicId,
        'username' => $username,
        'password_hash' => password_hash(bin2hex(random_bytes(24)), PASSWORD_DEFAULT),
        'display_name' => $label,
    ]);
    $roleUserId = (int) $pdo->lastInsertId();
    $roleIdStatement->execute(['code' => $roleCode]);
    $roleId = $roleIdStatement->fetchColumn();
    if ($roleId === false) throw new RuntimeException("The {$roleCode} role is missing after migrations.");
    $assignBusinessRole->execute([
        'user_id' => $roleUserId,
        'business_id' => (int) $pdo->query("SELECT id FROM pos_businesses WHERE code = " . $pdo->quote($prefix))->fetchColumn(),
        'role_id' => (int) $roleId,
    ]);
    return new AuthenticatedPrincipal(
        1, $roleUserId, $publicId, $username, $label, false,
        hash('sha256', str_repeat('r', 43)), new DateTimeImmutable('+1 hour'),
    );
};
$cashierActor = $createRoleActor('cashier', 'CI Cashier');

// A branch-only cashier grant must not leak into another branch of the same business.
$secondBranchPublicId = $uuid();
$insertBranch = $pdo->prepare(
    'INSERT INTO pos_branches (public_id, business_id, code, name)
     VALUES (:public_id, :business_id, :code, :name)'
);
$insertBranch->execute([
    'public_id' => $secondBranchPublicId,
    'business_id' => $businessId,
    'code' => $prefix . '-branch-2',
    'name' => 'CI Isolated Branch',
]);
$secondBranchId = (int) $pdo->lastInsertId();
$branchCashierPublicId = $uuid();
$branchCashierUsername = $prefix . '-branch-cashier';
$insertRoleUser->execute([
    'public_id' => $branchCashierPublicId,
    'username' => $branchCashierUsername,
    'password_hash' => password_hash(bin2hex(random_bytes(24)), PASSWORD_DEFAULT),
    'display_name' => 'CI Branch Cashier',
]);
$branchCashierUserId = (int) $pdo->lastInsertId();
$roleIdStatement->execute(['code' => 'cashier']);
$cashierRoleIdValue = $roleIdStatement->fetchColumn();
if ($cashierRoleIdValue === false) throw new RuntimeException('The cashier role is missing after migrations.');
$cashierRoleId = (int) $cashierRoleIdValue;
$pdo->prepare(
    'INSERT INTO app_user_branch_roles (user_id, branch_id, role_id)
     VALUES (:user_id, :branch_id, :role_id)'
)->execute([
    'user_id' => $branchCashierUserId,
    'branch_id' => $branchId,
    'role_id' => $cashierRoleId,
]);
$branchCashierActor = new AuthenticatedPrincipal(
    1, $branchCashierUserId, $branchCashierPublicId, $branchCashierUsername, 'CI Branch Cashier', false,
    hash('sha256', str_repeat('b', 43)), new DateTimeImmutable('+1 hour'),
);
$secondBranchScope = new BusinessScope($businessId, $businessPublicId, $secondBranchId, $secondBranchPublicId);
$waiterActor = $createRoleActor('waiter', 'CI Waiter');
$unassignedActor = new AuthenticatedPrincipal(
    1, 999999999, $uuid(), 'ci-no-role', 'CI No Role', false,
    hash('sha256', str_repeat('n', 43)), new DateTimeImmutable('+1 hour'),
);
$actor = new AuthenticatedPrincipal(
    1, $userId, $userPublicId, $prefix, 'CI Payment Manager', false,
    hash('sha256', str_repeat('p', 43)), new DateTimeImmutable('+1 hour'),
);

// Exercise the actual permission middleware, not only PermissionService in isolation.
$permissionMiddleware = new PermissionMiddleware(
    $permissionService,
    $scopeResolver,
    'register.manage',
    true,
);
$middlewareRequest = new Request('POST', '/test', [
    'x-business-id' => $businessPublicId,
    'x-branch-id' => $branchPublicId,
], '', $uuid(), ['principal' => $cashierActor]);
$middlewareReachedHandler = false;
$middlewareResponse = $permissionMiddleware(
    $middlewareRequest,
    [],
    static function (Request $request) use (&$middlewareReachedHandler, $businessId, $branchId): \PersiaCoder\PosV3\Http\Response {
        $middlewareReachedHandler = true;
        $resolved = $request->attribute('business_scope');
        if (!$resolved instanceof BusinessScope || $resolved->businessId !== $businessId || $resolved->branchId !== $branchId) {
            throw new RuntimeException('Permission middleware did not attach the resolved business scope.');
        }
        return \PersiaCoder\PosV3\Http\Response::success(['middleware' => 'passed']);
    },
);
$assert($middlewareReachedHandler && $middlewareResponse->status === 200,
    'Authorized cashier must pass through the real permission middleware.');
$deniedMiddleware = false;
try {
    (new PermissionMiddleware($permissionService, $scopeResolver, 'finance.manage', true))(
        $middlewareRequest, [], static fn (Request $request): \PersiaCoder\PosV3\Http\Response => \PersiaCoder\PosV3\Http\Response::success(),
    );
} catch (HttpException $error) {
    $deniedMiddleware = $error->status === 403 && $error->errorCode === 'permission_denied';
}
$assert($deniedMiddleware, 'The real permission middleware must reject a cashier without finance.manage.');
$unauthenticatedMiddleware = false;
try {
    (new PermissionMiddleware($permissionService, $scopeResolver, 'register.manage', true))(
        new Request('POST', '/test', [], '', $uuid()),
        [],
        static fn (Request $request): \PersiaCoder\PosV3\Http\Response => \PersiaCoder\PosV3\Http\Response::success(),
    );
} catch (HttpException $error) {
    $unauthenticatedMiddleware = $error->status === 401 && $error->errorCode === 'authentication_required';
}
$assert($unauthenticatedMiddleware, 'The real permission middleware must reject requests without a principal.');

$assert($permissionService->allows($actor, 'register.manage', $scope),
    'Manager role must be allowed to open and close cash sessions.');
$assert($permissionService->allows($branchCashierActor, 'register.manage', $scope),
    'Branch-assigned cashier must be allowed in the assigned branch.');
$assert(!$permissionService->allows($branchCashierActor, 'register.manage', $secondBranchScope),
    'Branch-assigned cashier must not receive permissions in another branch of the same business.');
$assert(!$permissionService->allows($branchCashierActor, 'finance.manage', $scope),
    'Branch-assigned cashier must not receive finance management permission.');
$assert($permissionService->allows($cashierActor, 'register.manage', $scope),
    'Cashier role must be allowed to open and close cash sessions.');
$assert(!$permissionService->allows($cashierActor, 'finance.manage', $scope),
    'Cashier role must not receive finance management permission.');
$assert(!$permissionService->allows($waiterActor, 'register.manage', $scope),
    'Waiter role must not be allowed to open or close cash sessions.');
$assert(!$permissionService->allows($waiterActor, 'finance.manage', $scope),
    'Waiter role must not receive finance management permission.');
$assert(!$permissionService->allows($unassignedActor, 'register.manage', $scope),
    'A user without a role must not be allowed to open or close cash sessions.');
$assert(!$permissionService->allows($unassignedActor, 'finance.manage', $scope),
    'A user without a role must not receive finance management permission.');
$service = new OrderPaymentService(
    $pdo,
    str_repeat('ci-payment-integration-key-', 2),
    new PermissionService(new PermissionRepository($pdo)),
);
$requestId = $uuid();
$ip = '127.0.0.1';

$first = $service->captureCash(
    $actor, $scope, $orderPublicId,
    ['amount' => 4000, 'cash_session_id' => $sessionPublicId],
    'ci-cash-capture-0001', $requestId, $ip,
);
$assert($first['status'] === 201 && $first['body']['data']['order']['payment_status'] === 'partially_paid',
    'First partial cash capture did not set partially_paid.');
$assert($first['body']['data']['order']['due_amount'] === 6000, 'Partial capture outstanding balance is incorrect.');

$replay = $service->captureCash(
    $actor, $scope, $orderPublicId,
    ['amount' => 4000, 'cash_session_id' => $sessionPublicId],
    'ci-cash-capture-0001', $requestId, $ip,
);
$assert($replay['replayed'] === true, 'Repeated cash capture was not served from idempotency storage.');

$overpaymentBlocked = false;
try {
    $service->captureCash(
        $actor, $scope, $orderPublicId,
        ['amount' => 6001, 'cash_session_id' => $sessionPublicId],
        'ci-cash-capture-0002-over', $requestId, $ip,
    );
} catch (HttpException $error) {
    $overpaymentBlocked = $error->status === 422 && $error->errorCode === 'payment_exceeds_balance';
}
$assert($overpaymentBlocked, 'Cash overpayment was not rejected using the server-side balance.');

$second = $service->captureCash(
    $actor, $scope, $orderPublicId,
    ['amount' => 6000, 'cash_session_id' => $sessionPublicId],
    'ci-cash-capture-0002', $requestId, $ip,
);
$assert($second['body']['data']['order']['payment_status'] === 'paid'
    && $second['body']['data']['order']['due_amount'] === 0,
    'Final cash capture did not settle the order.');

$summary = $service->list($scope, $orderPublicId);
$assert($summary['captured_amount'] === 10000 && $summary['due_amount'] === 0
    && count($summary['payments']) === 2 && count($summary['refunds']) === 0,
    'Payment summary did not reflect the two captured cash payments.');

$paymentOne = (string) $first['body']['data']['payment']['id'];
$paymentTwo = (string) $second['body']['data']['payment']['id'];
$refundOne = $service->refundCash(
    $actor, $scope, $orderPublicId, $paymentOne,
    ['amount' => 1500, 'cash_session_id' => $sessionPublicId, 'reason' => 'CI partial refund', 'confirm' => true],
    'ci-cash-refund-0001', $requestId, $ip,
);
$assert($refundOne['body']['data']['order']['payment_status'] === 'partially_refunded',
    'Partial refund did not set the order payment status to partially_refunded.');
$refundReplay = $service->refundCash(
    $actor, $scope, $orderPublicId, $paymentOne,
    ['amount' => 1500, 'cash_session_id' => $sessionPublicId, 'reason' => 'CI partial refund', 'confirm' => true],
    'ci-cash-refund-0001', $requestId, $ip,
);
$assert($refundReplay['replayed'] === true, 'Repeated cash refund was not served from idempotency storage.');

$overRefundBlocked = false;
try {
    $service->refundCash(
        $actor, $scope, $orderPublicId, $paymentOne,
        ['amount' => 2501, 'cash_session_id' => $sessionPublicId, 'reason' => 'CI over-refund attempt', 'confirm' => true],
        'ci-cash-refund-over-limit', $requestId, $ip,
    );
} catch (HttpException $error) {
    $overRefundBlocked = $error->status === 422 && $error->errorCode === 'refund_exceeds_refundable_amount';
}
$assert($overRefundBlocked, 'Cash refund exceeded the remaining refundable amount for its payment.');

$service->refundCash(
    $actor, $scope, $orderPublicId, $paymentOne,
    ['amount' => 2500, 'cash_session_id' => $sessionPublicId, 'reason' => 'CI complete first payment refund', 'confirm' => true],
    'ci-cash-refund-0002', $requestId, $ip,
);
$lastRefund = $service->refundCash(
    $actor, $scope, $orderPublicId, $paymentTwo,
    ['amount' => 6000, 'cash_session_id' => $sessionPublicId, 'reason' => 'CI complete second payment refund', 'confirm' => true],
    'ci-cash-refund-0003', $requestId, $ip,
);
$assert($lastRefund['body']['data']['order']['payment_status'] === 'refunded'
    && $lastRefund['body']['data']['order']['due_amount'] === 0,
    'Full refund did not set refunded with zero collectible balance.');

$sessionQuery = $pdo->prepare(
    'SELECT expected_cash_amount FROM pos_cash_sessions
     WHERE id = :id AND business_id = :business_id AND branch_id = :branch_id'
);
$sessionQuery->execute(['id' => $sessionId, 'business_id' => $businessId, 'branch_id' => $branchId]);
$assert((int) $sessionQuery->fetchColumn() === 0, 'Cash session expected amount did not reconcile after full refunds.');

$count = static function (PDO $pdo, string $sql, array $params): int {
    $statement = $pdo->prepare($sql);
    $statement->execute($params);
    return (int) $statement->fetchColumn();
};
$params = ['business_id' => $businessId, 'branch_id' => $branchId, 'order_id' => $orderId];
$assert($count($pdo, 'SELECT COUNT(*) FROM pos_payments WHERE business_id = :business_id AND branch_id = :branch_id AND order_id = :order_id', $params) === 2,
    'Idempotent payment retry created a duplicate payment row.');
$assert($count($pdo, 'SELECT COUNT(*) FROM pos_refunds WHERE business_id = :business_id AND branch_id = :branch_id AND order_id = :order_id AND status = \'succeeded\'', $params) === 3,
    'Idempotent refund retry created a duplicate refund row.');
$assert($count($pdo, 'SELECT COUNT(*) FROM pos_payment_events WHERE business_id = :business_id AND branch_id = :branch_id', ['business_id' => $businessId, 'branch_id' => $branchId]) === 5,
    'Payment event ledger does not contain exactly one event per capture/refund.');
$assert($count($pdo, 'SELECT COUNT(*) FROM pos_cash_movements WHERE business_id = :business_id AND branch_id = :branch_id', ['business_id' => $businessId, 'branch_id' => $branchId]) === 5,
    'Cash movements do not contain exactly one row per capture/refund.');

$finalSummary = $service->list($scope, $orderPublicId);
$assert($finalSummary['captured_amount'] === 10000 && $finalSummary['refunded_amount'] === 10000
    && $finalSummary['due_amount'] === 0 && $finalSummary['payment_status'] === 'refunded'
    && count($finalSummary['refunds']) === 3,
    'Final payment/refund summary is inconsistent.');

$fullyRefundedPaymentBlocked = false;
try {
    $service->captureCash(
        $actor, $scope, $orderPublicId,
        ['amount' => 10000, 'cash_session_id' => $sessionPublicId],
        'ci-cash-capture-after-refund', $requestId, $ip,
    );
} catch (HttpException $error) {
    $fullyRefundedPaymentBlocked = $error->status === 409 && $error->errorCode === 'order_fully_refunded';
}
$assert($fullyRefundedPaymentBlocked, 'A fully refunded order accepted a new cash capture.');


$cashRegisters = new \PersiaCoder\PosV3\Finance\CashRegisterService(
    $pdo,
    str_repeat('ci-cash-register-integration-key-', 2),
);

// A zero-variance close must close the session and preserve the counted/expected values.
$closeBalanced = $cashRegisters->closeSession(
    $actor, $scope, $sessionPublicId,
    ['counted_cash_amount' => 0],
    'ci-cash-close-balanced-0001', $requestId, $ip,
);
$assert($closeBalanced['body']['data']['status'] === 'closed'
    && $closeBalanced['body']['data']['expected_cash_amount'] === 0
    && $closeBalanced['body']['data']['counted_cash_amount'] === 0
    && $closeBalanced['body']['data']['difference_amount'] === 0,
    'A balanced cash session did not close with a zero variance.');

// Exercise the supported session lifecycle with a float, cash-in/out and a variance review.
$open = $cashRegisters->openSession(
    $actor, $scope, $registerPublicId,
    ['opening_amount' => 5000],
    'ci-cash-open-review-0001', $requestId, $ip,
);
$reviewSessionId = (string) $open['body']['data']['session']['id'];
$assert($open['body']['data']['session']['expected_cash_amount'] === 5000,
    'Opening float was not included in the expected cash balance.');

$cashIn = $cashRegisters->createManualMovement(
    $actor, $scope, $reviewSessionId,
    ['direction' => 'in', 'amount' => 500, 'reason' => 'CI cash deposit'],
    'ci-cash-manual-in-0001', $requestId, $ip,
);
$assert($cashIn['body']['data']['expected_cash_amount'] === 5500,
    'Manual cash-in did not increase the expected balance.');

$cashOut = $cashRegisters->createManualMovement(
    $actor, $scope, $reviewSessionId,
    ['direction' => 'out', 'amount' => 1000, 'reason' => 'CI petty cash withdrawal'],
    'ci-cash-manual-out-0001', $requestId, $ip,
);
$assert($cashOut['body']['data']['expected_cash_amount'] === 4500,
    'Manual cash-out did not decrease the expected balance.');

// Replaying the same movement key must return the original result without a second ledger row.
$cashOutReplay = $cashRegisters->createManualMovement(
    $actor, $scope, $reviewSessionId,
    ['direction' => 'out', 'amount' => 1000, 'reason' => 'CI petty cash withdrawal'],
    'ci-cash-manual-out-0001', $requestId, $ip,
);
$assert($cashOutReplay['replayed'] === true
    && $cashOutReplay['body']['data']->expected_cash_amount === 4500,
    'A repeated manual cash-out was not idempotently replayed.');

$movementCount = $pdo->prepare(
    'SELECT COUNT(*) FROM pos_cash_movements
     WHERE business_id = :business_id AND branch_id = :branch_id AND session_id = :session_id
       AND movement_type = :movement_type'
);
$reviewSessionQuery = $pdo->prepare(
    'SELECT id FROM pos_cash_sessions
     WHERE business_id = :business_id AND branch_id = :branch_id AND public_id = :public_id'
);
$reviewSessionQuery->execute([
    'business_id' => $businessId,
    'branch_id' => $branchId,
    'public_id' => $reviewSessionId,
]);
$reviewSessionDbId = (int) $reviewSessionQuery->fetchColumn();
$movementCount->execute([
    'business_id' => $businessId,
    'branch_id' => $branchId,
    'session_id' => $reviewSessionDbId,
    'movement_type' => 'manual_out',
]);
$assert((int) $movementCount->fetchColumn() === 1,
    'An idempotent manual cash-out retry created a duplicate cash movement.');

$overdraftBlocked = false;
try {
    $cashRegisters->createManualMovement(
        $actor, $scope, $reviewSessionId,
        ['direction' => 'out', 'amount' => 4501, 'reason' => 'CI overdraft attempt'],
        'ci-cash-manual-out-overdraft', $requestId, $ip,
    );
} catch (HttpException $error) {
    $overdraftBlocked = $error->status === 409 && $error->errorCode === 'cash_balance_insufficient';
}
$assert($overdraftBlocked, 'A manual cash-out exceeding the expected balance was not rejected.');

$closeVariance = $cashRegisters->closeSession(
    $actor, $scope, $reviewSessionId,
    ['counted_cash_amount' => 4400],
    'ci-cash-close-variance-0001', $requestId, $ip,
);
$assert($closeVariance['body']['data']['status'] === 'requires_review'
    && $closeVariance['body']['data']['expected_cash_amount'] === 4500
    && $closeVariance['body']['data']['counted_cash_amount'] === 4400
    && $closeVariance['body']['data']['difference_amount'] === -100,
    'A cash session variance did not enter requires_review with the correct signed difference.');

$review = $cashRegisters->reviewSession(
    $actor, $scope, $reviewSessionId,
    ['review_note' => 'CI variance checked and accepted'],
    'ci-cash-review-0001', $requestId, $ip,
);
$assert($review['body']['data']['status'] === 'closed'
    && $review['body']['data']['reviewed'] === true,
    'A reviewed cash session did not transition from requires_review to closed.');

$closedSessionMovementBlocked = false;
try {
    $cashRegisters->createManualMovement(
        $actor, $scope, $reviewSessionId,
        ['direction' => 'in', 'amount' => 100, 'reason' => 'CI closed-session mutation attempt'],
        'ci-cash-manual-after-close', $requestId, $ip,
    );
} catch (HttpException $error) {
    $closedSessionMovementBlocked = $error->status === 409 && $error->errorCode === 'cash_session_not_open';
}
$assert($closedSessionMovementBlocked, 'A closed cash session accepted a new manual movement.');

$registerRows = $cashRegisters->list($scope)['registers'];
$reviewedRegister = array_values(array_filter(
    $registerRows,
    static fn (array $register): bool => $register['id'] === $registerPublicId,
))[0] ?? null;
$assert(is_array($reviewedRegister) && $reviewedRegister['active_session'] === null,
    'A closed and reviewed register still exposes an active session.');

echo "V3 cash payment/refund MySQL integration checks passed." . PHP_EOL;
