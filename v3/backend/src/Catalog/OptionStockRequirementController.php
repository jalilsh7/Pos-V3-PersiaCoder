<?php
declare(strict_types=1);

namespace PersiaCoder\PosV3\Catalog;

use PersiaCoder\PosV3\Auth\BusinessScope;
use PersiaCoder\PosV3\Http\HttpException;
use PersiaCoder\PosV3\Http\Request;
use PersiaCoder\PosV3\Http\Response;

final readonly class OptionStockRequirementController
{
    public function __construct(private OptionStockRequirementService $service) {}

    public function show(Request $r,array $p): Response
    {
        return Response::success(['requirements'=>$this->service->list($this->scope($r),(string)($p['optionPublicId']??''))]);
    }

    public function replace(Request $r,array $p): Response
    {
        $type=strtolower(trim($r->header('content-type')??''));
        if (!preg_match('/^application\\/json(?:\\s*;|$)/',$type)) throw new HttpException(415,'unsupported_media_type','Content-Type must be application/json.');
        $payload=$r->json();
        if (!is_array($payload['requirements']??null)) throw new HttpException(422,'option_stock_requirements_invalid','فهرست مواد اولیه الزامی است.');
        return Response::success(['requirements'=>$this->service->replace($this->scope($r),(string)($p['optionPublicId']??''),$payload['requirements'])]);
    }

    private function scope(Request $r): BusinessScope
    {
        $scope=$r->attribute('business_scope');
        if (!$scope instanceof BusinessScope) throw new HttpException(400,'business_context_required','A valid business scope is required.');
        return $scope;
    }
}
