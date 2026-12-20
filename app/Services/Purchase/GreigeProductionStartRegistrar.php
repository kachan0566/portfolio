<?php

namespace App\Services\Purchase;

use App\Models\Master\Material;
use App\Models\Purchase\GreigeProductionStart;
use App\Models\Purchase\GreigeProductionStartLine;
use App\Models\Purchase\PurchaseOrder;
use App\Models\Purchase\PurchaseOrderLine;
use App\Models\Recipe\GreigeRecipe;
use App\Models\Yarn\YarnAllocation;
use App\Services\Yarn\YarnStockMovementRecorder;
use App\Support\Core\BusinessDate;
use App\Support\Purchase\GreigeProductionProgress;
use App\Support\Qty\QtyHelper;
use App\Support\Yarn\YarnInventory;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * 生機の生産開始を登録する本体。書き込みの公開は register 1つ。
 *
 * 窓口が対象と選んだ行だけを渡す。許可外・対象外はこのクラスに来ない。
 * 同じ印の成功済みは先頭で見て ok。選択・数量で止まったら kind=A。通ったら必要量を出し、実在庫と比べる。足りなければ B。出せなければ D。
 * 足りれば登録1回・実績・消費・引当減らしを書いて ok。入口の可否 canOpenStart は使わない。
 * 材料不足の表示は yarnRequirementsForUnstarted が、未開始分を yarnRequirementsForLines に渡すだけである。register は呼ばない。
 */
class GreigeProductionStartRegistrar
{
    /**
     * 選んだ明細と今回開始を受け取り、認められるか判定してから後続へ進める。
     *
     * 処理の流れ:
     * 1. 同じ発注×同じ印の登録1回があれば ok（判定も書き込みもしない）
     * 2. 選んだ行が 0 件なら A（欄の理由なし）
     * 3. 同じ明細IDが2件以上なら A（合算しない）
     * 4. 各行の今回開始を文字列のまま見て、数字でなければ形式の A
     * 5. 数字なら 0.25反刻みかを見て、登録時点の開始可能と比べる
     * 6. 形式・上限の不備が1件でもあれば全体 A。通ったら必要量を計算する。出せなければ D
     * 7. 発注・糸マスタ・引当を止め、実在庫と比べる。不足なら B。足りれば登録1回・実績・消費・引当減らしを書いて ok
     *
     * @param  int  $purchaseOrderId  URL の発注 ID。対象判定済みの生機発注。糸の確認で使う
     * @param  string  $requestId  画面の印（UUID文字列）。成功済みの確認と、登録1回の行に書く
     * @param  list<array{purchase_order_line_id: int, qty_tan: mixed}>  $lines  選んだ行だけ。今回開始は文字列のまま
     * @return array{
     *     kind: string,
     *     message: string,
     *     line_errors: array<int, string>,
     *     yarn_shortages?: list<array{material_sku: string, required_kg: float, stock_kg: float, shortage_kg: float}>,
     *     yarn_shortage_by_sku?: array<string, array<string, float>>
     * }  成功と同じ印は kind=ok。A／B／D の案内
     */
    public function register(int $purchaseOrderId, string $requestId, array $lines): array
    {
        $alreadyStarted = GreigeProductionStart::query()
            ->where('purchase_order_id', $purchaseOrderId)
            ->where('request_id', $requestId)
            ->exists();
        if ($alreadyStarted) {
            return [
                'kind' => 'ok',
                'message' => '生産開始は既に登録されています。',
                'line_errors' => [],
            ];
        }

        if (count($lines) === 0) {
            return [
                'kind' => 'A',
                'message' => '対象の明細を1件以上選んでください',
                'line_errors' => [],
            ];
        }

        $lineIds = [];
        foreach ($lines as $row) {
            $lineIds[] = $row['purchase_order_line_id'];
        }
        if (count($lineIds) !== count(array_unique($lineIds))) {
            return [
                'kind' => 'A',
                'message' => '入力内容に不備があります。今回の登録は全件中止されました。',
                'line_errors' => [],
            ];
        }

        $lineErrors = [];
        foreach ($lines as $row) {
            $lineId = $row['purchase_order_line_id'];
            $raw = (string) $row['qty_tan'];

            if (! is_numeric($raw) || ! QtyHelper::isValidTanStep((float) $raw)) {
                $lineErrors[$lineId] = '数量を、0.25反以上・0.25反刻みの数値で入力してください';
                continue;
            }

            $orderLine = PurchaseOrderLine::query()->find($lineId);
            if ($orderLine === null) {
                continue;
            }

            $limit = GreigeProductionProgress::forLine($orderLine)['unstarted_qty_tan'];
            $qty = (float) $raw;
            if ($qty > $limit) {
                $limitLabel = abs($limit - round($limit)) < 0.0001
                    ? (string) (int) round($limit)
                    : number_format($limit, QtyHelper::TAN_DECIMALS, '.', '');
                $lineErrors[$lineId] = $limitLabel.'反以下で入力してください。';
            }
        }

        if ($lineErrors !== []) {
            return [
                'kind' => 'A',
                'message' => '入力内容に不備があります。今回の登録は全件中止されました。',
                'line_errors' => $lineErrors,
            ];
        }

        $yarnResult = $this->yarnRequirementsForLines($lines);
        if ($yarnResult['kind'] === 'D') {
            return [
                'kind' => 'D',
                'message' => '登録できませんでした。内容は変わっていません。もう一度「生産開始登録」を押してください。',
                'line_errors' => [],
                'yarn_shortages' => [],
                'yarn_shortage_by_sku' => [],
            ];
        }

        $requiredKgByMaterialId = $yarnResult['required_kg_by_material_id'];
        $unroundedKgByGreigeSkuAndMaterialSku = $yarnResult['unrounded_kg_by_greige_sku_and_material_sku'];

        try {
            DB::beginTransaction();

            PurchaseOrder::query()->lockForUpdate()->find($purchaseOrderId);

            $materialIds = array_keys($requiredKgByMaterialId);
            sort($materialIds);
            Material::query()->whereIn('id', $materialIds)->orderBy('id')->lockForUpdate()->get();

            YarnAllocation::query()->where('purchase_order_id', $purchaseOrderId)->lockForUpdate()->get();

            $yarnShortages = [];
            $shortageMaterialSkus = [];

            foreach ($requiredKgByMaterialId as $materialId => $requiredKg) {
                $stockKg = YarnInventory::effectiveStockKg((int) $materialId);
                if ($requiredKg > $stockKg) {
                    $material = Material::query()->find($materialId);
                    $materialSku = $material->sku;
                    $yarnShortages[] = [
                        'material_sku' => $materialSku,
                        'required_kg' => $requiredKg,
                        'stock_kg' => $stockKg,
                        'shortage_kg' => $requiredKg - $stockKg,
                    ];
                    $shortageMaterialSkus[] = $materialSku;
                }
            }

            if ($yarnShortages !== []) {
                $yarnShortageBySku = [];
                foreach ($unroundedKgByGreigeSkuAndMaterialSku as $greigeSku => $byMaterialSku) {
                    foreach ($byMaterialSku as $materialSku => $unroundedKg) {
                        if (in_array($materialSku, $shortageMaterialSkus, true)) {
                            $yarnShortageBySku[$greigeSku][$materialSku] = $unroundedKg;
                        }
                    }
                }

                DB::rollBack();

                return [
                    'kind' => 'B',
                    'message' => '糸在庫が不足しています。今回の登録は全件中止されました。開始数量を修正して再登録してください。',
                    'line_errors' => [],
                    'yarn_shortages' => $yarnShortages,
                    'yarn_shortage_by_sku' => $yarnShortageBySku,
                ];
            }

            $start = GreigeProductionStart::query()->create([
                'request_id' => $requestId,
                'purchase_order_id' => $purchaseOrderId,
            ]);

            foreach ($lines as $row) {
                GreigeProductionStartLine::query()->create([
                    'greige_production_start_id' => $start->id,
                    'purchase_order_line_id' => $row['purchase_order_line_id'],
                    'qty_tan' => $row['qty_tan'],
                ]);
            }

            $registeredOn = BusinessDate::today();
            foreach ($requiredKgByMaterialId as $materialId => $requiredKg) {
                YarnStockMovementRecorder::recordProductionStartConsumption(
                    $start,
                    (int) $materialId,
                    $requiredKg,
                    $registeredOn,
                );
            }

            YarnAllocation::decreaseForProductionStart($purchaseOrderId, $requiredKgByMaterialId);

            DB::commit();

            return [
                'kind' => 'ok',
                'message' => '生産開始を登録しました。',
                'line_errors' => [],
            ];
        } catch (Throwable) {
            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }

            return [
                'kind' => 'D',
                'message' => '登録できませんでした。内容は変わっていません。もう一度「生産開始登録」を押してください。',
                'line_errors' => [],
                'yarn_shortages' => [],
                'yarn_shortage_by_sku' => [],
            ];
        }
    }

    /**
     * 選んだ明細の今回開始から、糸ごとの必要kgを出す。表には書かない。
     *
     * 処理の流れ:
     * 1. 各行で発注明細の長さとレシピを読む。明細・長さ・レシピ・糸が欠けていれば D
     * 2. まだ丸めずに qty_per_m × 見積m × (1 + ロス率) を、糸IDごと・品番ごとに足す
     * 3. 糸IDごとに足したあと小数第3位に丸める。0.000 なら D
     *
     * @param  list<array{purchase_order_line_id: int, qty_tan: mixed}>  $lines  選んだ行。今回開始はそのまま
     * @return array{
     *     kind: 'ok'|'D',
     *     required_kg_by_material_id: array<int, float>,
     *     unrounded_kg_by_greige_sku_and_material_sku: array<string, array<string, float>>
     * }  ok のとき糸ごとの必要kg。出せなければ D で中身は空
     */
    public function yarnRequirementsForLines(array $lines): array
    {
        $sumsByMaterialId = [];
        $unroundedKgByGreigeSkuAndMaterialSku = [];

        foreach ($lines as $row) {
            $orderLine = PurchaseOrderLine::query()->find($row['purchase_order_line_id']);
            $qtyTan = (float) $row['qty_tan'];
            if ($orderLine === null || $orderLine->meters_per_tan === null) {
                return [
                    'kind' => 'D',
                    'required_kg_by_material_id' => [],
                    'unrounded_kg_by_greige_sku_and_material_sku' => [],
                ];
            }

            $metersPerTan = $orderLine->meters_per_tan;
            $estimatedMeters = $qtyTan * $metersPerTan;

            $recipe = GreigeRecipe::query()->where('greige_id', $orderLine->greige_id)->first();
            if ($recipe === null) {
                return [
                    'kind' => 'D',
                    'required_kg_by_material_id' => [],
                    'unrounded_kg_by_greige_sku_and_material_sku' => [],
                ];
            }

            $greigeSku = $orderLine->greige->sku;
            $lossRate = (float) $recipe->loss_rate;

            foreach ($recipe->lines as $recipeLine) {
                $material = $recipeLine->material;
                if ($material === null) {
                    return [
                        'kind' => 'D',
                        'required_kg_by_material_id' => [],
                        'unrounded_kg_by_greige_sku_and_material_sku' => [],
                    ];
                }

                $lineKg = (float) $recipeLine->qty_per_m * $estimatedMeters * (1 + $lossRate);
                $materialId = (int) $recipeLine->material_id;
                $materialSku = $material->sku;

                $sumsByMaterialId[$materialId] = ($sumsByMaterialId[$materialId] ?? 0) + $lineKg;
                $unroundedKgByGreigeSkuAndMaterialSku[$greigeSku][$materialSku] =
                    ($unroundedKgByGreigeSkuAndMaterialSku[$greigeSku][$materialSku] ?? 0) + $lineKg;
            }
        }

        $requiredKgByMaterialId = [];
        foreach ($sumsByMaterialId as $materialId => $sumKg) {
            $roundedKg = round($sumKg, 3);
            if ($roundedKg == 0.000) {
                return [
                    'kind' => 'D',
                    'required_kg_by_material_id' => [],
                    'unrounded_kg_by_greige_sku_and_material_sku' => [],
                ];
            }
            $requiredKgByMaterialId[$materialId] = $roundedKg;
        }

        return [
            'kind' => 'ok',
            'required_kg_by_material_id' => $requiredKgByMaterialId,
            'unrounded_kg_by_greige_sku_and_material_sku' => $unroundedKgByGreigeSkuAndMaterialSku,
        ];
    }

    /**
     * まだ開始していない分の必要糸量を、材料不足の判定用に返す。表には書かない。
     *
     * 処理の流れ:
     * 1. 明細ごとに forLine の unstarted_qty_tan を取る。0 以下は除く
     * 2. 一覧の1行だけ見るときは、その発注明細 ID の行だけ残す
     * 3. 残った反数を yarnRequirementsForLines に渡す（register は呼ばない）
     * 4. 出せなければ空配列（不足なしとして扱う）
     *
     * @param  PurchaseOrder  $order  生機発注。明細の未開始反数とレシピ参照に使う
     * @param  int|null  $purchaseOrderLineId  一覧の1行だけ見るときの発注明細 ID。null なら発注の全明細
     * @return list<object{material_id: int, required_kg: float}>  未開始分の必要kg。未開始0・D のときは空
     */
    public function yarnRequirementsForUnstarted(PurchaseOrder $order, ?int $purchaseOrderLineId = null): array
    {
        $order->loadMissing('lines');
        $selected = [];

        foreach ($order->lines as $line) {
            if ($purchaseOrderLineId !== null && (int) $line->id !== $purchaseOrderLineId) {
                continue;
            }

            $unstartedQtyTan = GreigeProductionProgress::forLine($line)['unstarted_qty_tan'];
            if ($unstartedQtyTan <= 0) {
                continue;
            }

            $selected[] = [
                'purchase_order_line_id' => (int) $line->id,
                'qty_tan' => $unstartedQtyTan,
            ];
        }

        if ($selected === []) {
            return [];
        }

        $result = $this->yarnRequirementsForLines($selected);
        if ($result['kind'] !== 'ok') {
            return [];
        }

        $requirements = [];
        foreach ($result['required_kg_by_material_id'] as $materialId => $requiredKg) {
            $requirements[] = (object) [
                'material_id' => (int) $materialId,
                'required_kg' => (float) $requiredKg,
            ];
        }

        return $requirements;
    }
}
