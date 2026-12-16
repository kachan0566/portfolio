<?php

namespace App\Services\Yarn;

use App\Models\Purchase\GreigeProductionStart;
use App\Models\Receiving\ReceivingLine;
use App\Models\Yarn\YarnStockMovement;
use App\Support\Yarn\YarnMovementReference;
use App\Support\Yarn\YarnMovementType;

/**
 * 糸の増減記録を、入荷・調整・生産開始の消費として表 yarn_stock_movements に書く係。
 */
final class YarnStockMovementRecorder
{
    /**
     * 生機の生産開始1回について、1種類の糸の消費を1行書く。
     *
     * 処理の流れ:
     * 1. 同じ登録1回×同じ糸の消費行があれば書かない
     * 2. なければ qty_kg を小数第3位に丸めて負の数で1行作る
     * 3. note は入れない（NULL）。糸入荷のデフォルト備考は使わない
     *
     * @param  GreigeProductionStart  $start  登録1回の行。reference_id にその id を使う
     * @param  int  $materialId  糸マスタの内部 ID（materials.id）
     * @param  float  $qtyKg  正の必要kg。記入係が負にして書く
     * @param  string  $movementDate  登録日（Y-m-d）。consumption の movement_date に入れる
     * @return void  戻り値はない（既存なら何もしない。無ければ insert のみ）
     */
    public static function recordProductionStartConsumption(
        GreigeProductionStart $start,
        int $materialId,
        float $qtyKg,
        string $movementDate,
    ): void {
        $exists = YarnStockMovement::query()
            ->where('reference_type', YarnMovementReference::GREIGE_PRODUCTION_START)
            ->where('reference_id', $start->id)
            ->where('movement_type', YarnMovementType::CONSUMPTION)
            ->where('material_id', $materialId)
            ->exists();

        if ($exists) {
            return;
        }

        YarnStockMovement::query()->create([
            'material_id' => $materialId,
            'movement_type' => YarnMovementType::CONSUMPTION,
            'qty_kg' => -round($qtyKg, 3),
            'reference_type' => YarnMovementReference::GREIGE_PRODUCTION_START,
            'reference_id' => $start->id,
            'movement_date' => $movementDate,
            'note' => null,
        ]);
    }

    public static function recordYarnReceiving(
        ReceivingLine $line,
        int $materialId,
        float $qtyKg,
        string $movementDate,
        ?string $note = null,
    ): void {
        if ($qtyKg <= 0) {
            return;
        }

        $qtyKg = round($qtyKg, 3);
        $refType = YarnMovementReference::RECEIVING_LINE;
        $refId = $line->id;

        $exists = YarnStockMovement::query()
            ->where('reference_type', $refType)
            ->where('reference_id', $refId)
            ->where('movement_type', YarnMovementType::RECEIVING)
            ->exists();

        if ($exists) {
            return;
        }

        $baseNote = $note ?? "入荷明細 #{$line->id}";

        YarnStockMovement::query()->create([
            'material_id' => $materialId,
            'movement_type' => YarnMovementType::RECEIVING,
            'qty_kg' => $qtyKg,
            'reference_type' => $refType,
            'reference_id' => $refId,
            'movement_date' => $movementDate,
            'note' => $baseNote,
        ]);

    }

    public static function recordAdjustment(
        int $materialId,
        float $qtyKg,
        string $movementDate,
        string $note = '初期在庫',
    ): void {
        if ($qtyKg <= 0) {
            return;
        }

        $exists = YarnStockMovement::query()
            ->where('material_id', $materialId)
            ->where('movement_type', YarnMovementType::ADJUSTMENT)
            ->where('reference_type', YarnMovementReference::MANUAL)
            ->whereNull('reference_id')
            ->exists();

        if ($exists) {
            return;
        }

        YarnStockMovement::query()->create([
            'material_id' => $materialId,
            'movement_type' => YarnMovementType::ADJUSTMENT,
            'qty_kg' => round($qtyKg, 3),
            'reference_type' => YarnMovementReference::MANUAL,
            'reference_id' => null,
            'movement_date' => $movementDate,
            'note' => $note,
        ]);
    }
}
