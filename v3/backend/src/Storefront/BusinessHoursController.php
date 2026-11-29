<?php
declare(strict_types=1);

namespace PersiaCoder\PosV3\Storefront;

use PersiaCoder\PosV3\Auth\BusinessScope;
use PersiaCoder\PosV3\Http\HttpException;
use PersiaCoder\PosV3\Http\Request;
use PersiaCoder\PosV3\Http\Response;

final readonly class BusinessHoursController
{
    public function __construct(private BusinessHoursService $hours) {}

    public function show(Request $request): Response
    {
        return Response::success($this->hours->show($this->scope($request)));
    }

    public function saveWeekly(Request $request): Response
    {
        $payload = $this->jsonPayload($request);
        if (!is_array($payload['weekly_schedule'] ?? null)) {
            throw new HttpException(422, 'weekly_schedule_required', 'برنامه هفتگی ساعات کاری الزامی است.');
        }
        return Response::success($this->hours->saveWeekly($this->scope($request), $payload['weekly_schedule']));
    }

    public function saveException(Request $request): Response
    {
        return Response::success([
            'exception' => $this->hours->saveException($this->scope($request), $this->jsonPayload($request)),
        ]);
    }

    public function setOverride(Request $request): Response
    {
        return Response::success([
            'override' => $this->hours->setOverride($this->scope($request), $this->jsonPayload($request)),
        ]);
    }

    private function jsonPayload(Request $request): array
    {
        $contentType = strtolower(trim($request->header('content-type') ?? ''));
        if (!preg_match('/^application\/json(?:\s*;|$)/', $contentType)) {
            throw new HttpException(415, 'unsupported_media_type', 'Content-Type must be application/json.');
        }
        return $request->json();
    }

    private function scope(Request $request): BusinessScope
    {
        $scope = $request->attribute('business_scope');
        if (!$scope instanceof BusinessScope) {
            throw new HttpException(400, 'business_context_required', 'A valid business scope is required.');
        }
        return $scope;
    }
}
