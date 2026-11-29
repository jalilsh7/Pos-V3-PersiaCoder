<?php
declare(strict_types=1);

namespace PersiaCoder\PosV3\Catalog;

use PDO;
use PersiaCoder\PosV3\Auth\BusinessScope;
use PersiaCoder\PosV3\Http\HttpException;

final readonly class OptionStockRequirementService
{
    public function __construct(private PDO $db) {}

    public function list(BusinessScope $scope, string $optionPublicId): array
    {
        $optionId = $this->optionId($scope->businessId, $optionPublicId);
        $s = $this->db->prepare(
            'SELECT si.public_id AS stock_item_public_id, si.code, si.name,
                    u.code AS unit_code, u.name AS unit_name,
                    osr.quantity, osr.waste_percent, osr.is_active
             FROM pos_option_stock_requirements osr
             INNER JOIN pos_stock_items si ON si.id=osr.stock_item_id AND si.business_id=osr.business_id
             INNER JOIN pos_units u ON u.id=si.base_unit_id
             WHERE osr.business_id=:business AND osr.option_id=:option
             ORDER BY si.name, si.id'
        );
        $s->execute(['business'=>$scope->businessId,'option'=>$optionId]);
        return array_map(static fn(array $r): array => [
            'stock_item_id'=>(string)$r['stock_item_public_id'],
            'code'=>(string)$r['code'], 'name'=>(string)$r['name'],
            'unit'=>['code'=>(string)$r['unit_code'],'name'=>(string)$r['unit_name']],
            'quantity'=>(string)$r['quantity'], 'waste_percent'=>(string)$r['waste_percent'],
            'is_active'=>(bool)$r['is_active'],
        ], $s->fetchAll(PDO::FETCH_ASSOC));
    }

    public function replace(BusinessScope $scope, string $optionPublicId, array $requirements): array
    {
        if (count($requirements) > 30 || !array_is_list($requirements)) {
            throw new HttpException(422,'option_stock_requirements_invalid','حداکثر ۳۰ ماده اولیه برای هر افزودنی قابل ثبت است.');
        }
        $optionId = $this->optionId($scope->businessId, $optionPublicId);
        $normalized = [];
        foreach ($requirements as $entry) {
            if (!is_array($entry) || !is_string($entry['stock_item_id'] ?? null)
                || !self::isUuid($entry['stock_item_id'])) {
                throw new HttpException(422,'option_stock_item_invalid','شناسه ماده اولیه معتبر نیست.');
            }
            $quantity = $entry['quantity'] ?? null;
            $waste = $entry['waste_percent'] ?? 0;
            if ((!is_string($quantity) && !is_int($quantity))
                || !preg_match('/^(?:0|[1-9][0-9]{0,11})(?:\\.[0-9]{1,6})?$/',(string)$quantity)
                || (float)$quantity <= 0
                || (!is_string($waste) && !is_int($waste) && !is_float($waste))
                || !is_numeric($waste) || (float)$waste < 0 || (float)$waste > 100) {
                throw new HttpException(422,'option_stock_quantity_invalid','مقدار مصرف باید مثبت و ضایعات بین صفر تا ۱۰۰ درصد باشد.');
            }
            $stockId = $this->stockItemId($scope->businessId,$entry['stock_item_id']);
            if ($stockId === null) throw new HttpException(404,'option_stock_item_not_found','ماده اولیه در این کسب‌وکار پیدا نشد.');
            if (isset($normalized[$stockId])) throw new HttpException(422,'option_stock_item_duplicate','هر ماده اولیه فقط یک‌بار قابل ثبت است.');
            $normalized[$stockId] = ['quantity'=>(string)$quantity,'waste'=>(string)$waste];
        }
        $this->db->beginTransaction();
        try {
            $lock = $this->db->prepare('SELECT id FROM pos_options WHERE business_id=:business AND id=:option FOR UPDATE');
            $lock->execute(['business'=>$scope->businessId,'option'=>$optionId]);
            if ($lock->fetchColumn() === false) throw new HttpException(404,'catalog_option_not_found','افزودنی پیدا نشد.');
            $delete = $this->db->prepare('DELETE FROM pos_option_stock_requirements WHERE business_id=:business AND option_id=:option');
            $delete->execute(['business'=>$scope->businessId,'option'=>$optionId]);
            $insert = $this->db->prepare(
                'INSERT INTO pos_option_stock_requirements
                 (business_id,option_id,stock_item_id,quantity,waste_percent,is_active)
                 VALUES (:business,:option,:stock,:quantity,:waste,1)'
            );
            foreach ($normalized as $stockId=>$row) {
                $insert->execute(['business'=>$scope->businessId,'option'=>$optionId,'stock'=>$stockId,'quantity'=>$row['quantity'],'waste'=>$row['waste']]);
            }
            $this->db->commit();
        } catch (\\Throwable $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $e;
        }
        return $this->list($scope,$optionPublicId);
    }

    private function optionId(int $businessId,string $publicId): int
    {
        if (!self::isUuid($publicId)) throw new HttpException(422,'catalog_option_id_invalid','شناسه افزودنی معتبر نیست.');
        $s=$this->db->prepare('SELECT id FROM pos_options WHERE business_id=:business AND public_id=:public LIMIT 1');
        $s->execute(['business'=>$businessId,'public'=>$publicId]);
        $id=$s->fetchColumn();
        if ($id===false) throw new HttpException(404,'catalog_option_not_found','افزودنی پیدا نشد.');
        return (int)$id;
    }

    private function stockItemId(int $businessId,string $publicId): ?int
    {
        $s=$this->db->prepare('SELECT id FROM pos_stock_items WHERE business_id=:business AND public_id=:public LIMIT 1');
        $s->execute(['business'=>$businessId,'public'=>$publicId]);
        $id=$s->fetchColumn();
        return $id===false?null:(int)$id;
    }

    private static function isUuid(string $v): bool
    {
        return (bool)preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i',$v);
    }
}
