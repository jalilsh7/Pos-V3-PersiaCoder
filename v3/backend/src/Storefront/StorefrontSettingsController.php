<?php
declare(strict_types=1);

namespace PersiaCoder\PosV3\Storefront;

use PersiaCoder\PosV3\Auth\BusinessScope;
use PersiaCoder\PosV3\Http\HttpException;
use PersiaCoder\PosV3\Http\Request;
use PersiaCoder\PosV3\Http\Response;

final readonly class StorefrontSettingsController
{
    public function __construct(private StorefrontSettingsService $settings) {}

    public function show(Request $request): Response
    {
        return Response::success($this->settings->show($this->scope($request)));
    }

    public function save(Request $request): Response
    {
        $this->requireJson($request);
        $payload = $request->json();
        if (!is_string($payload['branch_id'] ?? null) || !is_string($payload['custom_domain'] ?? null)) {
            throw new HttpException(422, 'storefront_settings_invalid', 'شعبه و دامنه فروشگاه الزامی هستند.');
        }
        return Response::success([
            'storefront' => $this->settings->save($this->scope($request), $payload['branch_id'], $payload['custom_domain']),
        ], [], 201);
    }

    public function verify(Request $request): Response
    {
        $this->requireJson($request);
        return Response::success($this->settings->verify($this->scope($request)));
    }

    private function scope(Request $request): BusinessScope
    {
        $scope = $request->attribute('business_scope');
        if (!$scope instanceof BusinessScope) {
            throw new HttpException(400, 'business_context_required', 'A valid business scope is required.');
        }
        return $scope;
    }

    private function requireJson(Request $request): void
    {
        $contentType = strtolower(trim($request->header('content-type') ?? ''));
        if (!preg_match('/^application\/json(?:\s*;|$)/', $contentType)) {
            throw new HttpException(415, 'unsupported_media_type', 'Content-Type must be application/json.');
        }
    }
}
