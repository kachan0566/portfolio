<?php

namespace Database\Seeders\Concerns;

use App\Models\Master\Material;
use App\Models\Purchase\PurchaseOrder;
use App\Models\Recipe\GreigeRecipe;
use App\Models\Recipe\GreigeRecipeLine;
use App\Models\Yarn\YarnAllocation;
use App\Services\Yarn\YarnStockMovementRecorder;
use App\Support\Yarn\YarnInventory;

/**
 * 生機発注の残り開始が、レシピ不足で止まらないようにする。
 *
 * 入荷確認用の発注は、もともとレシピを付けていなかった。
 * レシピが無いと開始登録が D で止まる。残開始がある明細でも使えるように、
 * 足りないレシピ・糸在庫・引当だけ足す。
 */
trait EnablesGreigeStartReadiness
{
    /**
     * レシピが無い生機へレシピを付け、糸在庫と引当が無ければ足す。
     *
     * 処理の流れ:
     * 1. 同じ発注ですでに使っている糸があれば、それを使う
     * 2. なければ $yarnSku の糸を探す。無ければ作る
     * 3. レシピが無い明細の生機へ、糸 0.2000 kg/m・ロス率 0.2500 のレシピを付ける
     * 4. その糸の引当が発注に無ければ 10000 kg を付ける
     * 5. その糸の実在庫が 0 以下なら、初期在庫 10000 kg を付ける
     *
     * 意図的に開始できない発注（引当なし・不足）では呼ばない。
     *
     * @param  PurchaseOrder  $order  対象の生機発注
     * @param  string  $yarnSku  新規に糸を作るときの品番
     * @param  string  $yarnName  新規に糸を作るときの表示名
     * @return void 不足分だけ足す。既にあれば何もしない
     */
    private function enableRemainingProductionStart(PurchaseOrder $order, string $yarnSku, string $yarnName): void
    {
        $order->loadMissing('lines.greige');

        $yarn = $this->firstYarnAlreadyUsedByOrder($order);
        if ($yarn === null) {
            $yarn = Material::query()->where('sku', $yarnSku)->first();
        }
        if ($yarn === null) {
            $yarn = Material::query()->create([
                'sku' => $yarnSku,
                'type' => Material::TYPE_YARN,
                'name' => $yarnName,
                'unit' => 'kg',
            ]);
        }

        foreach ($order->lines as $line) {
            if ($line->greige === null) {
                continue;
            }
            if (GreigeRecipe::query()->where('greige_id', $line->greige_id)->exists()) {
                continue;
            }

            $recipe = GreigeRecipe::query()->create([
                'greige_id' => $line->greige_id,
                'loss_rate' => 0.2500,
                'weaving_cost' => 100,
            ]);
            GreigeRecipeLine::query()->create([
                'greige_recipe_id' => $recipe->id,
                'material_id' => $yarn->id,
                'qty_per_m' => 0.2000,
            ]);
        }

        $hasAllocation = YarnAllocation::query()
            ->where('purchase_order_id', $order->id)
            ->where('material_id', $yarn->id)
            ->exists();
        if (! $hasAllocation) {
            YarnAllocation::query()->create([
                'purchase_order_id' => $order->id,
                'material_id' => $yarn->id,
                'qty_kg' => 10000.000,
            ]);
        }

        if (YarnInventory::effectiveStockKg((int) $yarn->id) <= 0.0) {
            YarnStockMovementRecorder::recordAdjustment(
                (int) $yarn->id,
                10000.000,
                '2026-12-01',
                '開始用の初期在庫 '.$yarn->sku,
            );
        }
    }

    /**
     * 発注明細の生機レシピがすでに指している糸を1件返す。
     *
     * @param  PurchaseOrder  $order  明細と生機を読む発注
     * @return Material|null 見つからなければ null
     */
    private function firstYarnAlreadyUsedByOrder(PurchaseOrder $order): ?Material
    {
        foreach ($order->lines as $line) {
            if ($line->greige_id === null) {
                continue;
            }

            $recipe = GreigeRecipe::query()
                ->where('greige_id', $line->greige_id)
                ->with('lines')
                ->first();
            $materialId = $recipe?->lines->first()?->material_id;
            if ($materialId === null) {
                continue;
            }

            $material = Material::query()->find($materialId);
            if ($material !== null) {
                return $material;
            }
        }

        return null;
    }
}
