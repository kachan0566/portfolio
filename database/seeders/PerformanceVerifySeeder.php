<?php

namespace Database\Seeders;

use App\Models\Inventory\GreigeRoll;
use App\Models\Inventory\ProductRoll;
use App\Models\Master\Greige;
use App\Models\Master\Material;
use App\Models\Master\ShipTo;
use App\Models\Master\Supplier;
use App\Models\Purchase\GreigeProductionStart;
use App\Models\Purchase\GreigeProductionStartLine;
use App\Models\Purchase\PurchaseOrder;
use App\Models\Purchase\PurchaseOrderLine;
use App\Models\Receiving\Receiving;
use App\Models\Receiving\ReceivingLine;
use App\Models\Recipe\GreigeRecipe;
use App\Models\Recipe\GreigeRecipeLine;
use App\Models\Yarn\YarnAllocation;
use App\Models\Yarn\YarnStockMovement;
use App\Services\Yarn\YarnStockMovementRecorder;
use App\Support\Master\ShipToType;
use App\Support\Purchase\PurchaseOrderStatus;
use App\Support\Purchase\PurchaseOrderType;
use App\Support\Yarn\YarnMovementReference;
use App\Support\Yarn\YarnMovementType;
use Database\Seeders\Concerns\EnablesGreigeStartReadiness;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * 検証用 MySQL（portfolio_verify）へ、性能測定 NF-03-01／NF-03-02 用の約1万件と測定用5明細を入れる。
 *
 * 開発用 portfolio では実行しない。DatabaseSeeder からは呼ばない。
 * 約10万件は作らない。背景は入荷済みなので、生機の入荷待ち一覧には出ない。
 * 2回目以降は背景をそのままにし、測定用5明細だけ作り直す。
 */
class PerformanceVerifySeeder extends Seeder
{
    use EnablesGreigeStartReadiness;

    /** このシーダーだけが書いてよい接続先 */
    private const VERIFY_DATABASE = 'portfolio_verify';

    /** 背景1セットが関連5表に足す行数。発注明細・開始実績・入荷明細・糸の増減・引当 */
    private const ROWS_PER_BUNDLE = 5;

    /** 約1万件にするためのセット数（5 × 2000 = 10000） */
    private const BUNDLE_COUNT = 2000;

    /** まとめて挿入する件数 */
    private const CHUNK_SIZE = 500;

    /** 開始の測定回数。発注をこの件数だけ先に置く */
    private const MEASUREMENT_RUNS = 5;

    /** 背景発注番号の接頭辞 */
    private const BACKGROUND_CODE_PREFIX = 'PO-NFB-';

    /** 開始測定の発注番号接頭辞 */
    private const START_CODE_PREFIX = 'PO-NFS-';

    /** 入荷測定の発注番号接頭辞 */
    private const RECEIVING_CODE_PREFIX = 'PO-NFR-';

    /**
     * 検証用DBだけに、約1万件の背景と測定用5明細を保存する。
     *
     * 処理の流れ:
     * 1. 接続先が portfolio_verify でなければ止める
     * 2. 背景が無ければ 2000 セット入れる。足りない途中状態なら止める
     * 3. 測定用の開始5発注・入荷5発注を消してから作り直す
     * 4. 件数の内訳と、測るときに使う発注番号を表示する
     *
     * @return void 保存と表示だけ行う
     */
    public function run(): void
    {
        $this->assertVerifyDatabase();
        DB::connection()->disableQueryLog();

        $supplier = $this->firstOrCreateSupplier();
        $shipTo = $this->firstOrCreateShipTo();

        DB::transaction(function () use ($supplier, $shipTo): void {
            $this->seedBackgroundIfNeeded($supplier, $shipTo);
            $this->resetMeasurementTargets($supplier, $shipTo);
        });
        $this->printGuide();
    }

    /**
     * 接続先が検証用であることを確認する。開発用では止める。
     *
     * @return void 合わなければ例外
     */
    private function assertVerifyDatabase(): void
    {
        $name = (string) config('database.connections.mysql.database');
        if ($name !== self::VERIFY_DATABASE) {
            throw new RuntimeException(
                'このシーダーは '.$name.' では実行できない。DB_DATABASE を portfolio_verify にしてから再実行する。'
            );
        }
    }

    /**
     * 背景用の加工先を1件返す。無ければ作る。
     *
     * @return Supplier 性能測定用の加工先
     */
    private function firstOrCreateSupplier(): Supplier
    {
        $existing = Supplier::query()->where('name', '性能測定用加工場')->first();
        if ($existing !== null) {
            return $existing;
        }

        return Supplier::query()->create([
            'name' => '性能測定用加工場',
            'type' => 'weaving',
        ]);
    }

    /**
     * 背景用の納品先を1件返す。無ければ作る。
     *
     * 生機発注の画面は染工場（dyeing）だけ出す。既存が倉庫なら種別に直す。
     *
     * @return ShipTo 性能測定用の納品先
     */
    private function firstOrCreateShipTo(): ShipTo
    {
        $existing = ShipTo::query()->where('name', '性能測定用納品先')->first();
        if ($existing !== null) {
            if ($existing->type !== ShipToType::DYEING) {
                $existing->update(['type' => ShipToType::DYEING]);
            }

            return $existing->refresh();
        }

        return ShipTo::query()->create([
            'name' => '性能測定用納品先',
            'type' => ShipToType::DYEING,
        ]);
    }

    /**
     * 背景 2000 セットが無ければ入れる。件数だけ足りないときは止める。
     *
     * @param  Supplier  $supplier  背景発注の加工先
     * @param  ShipTo  $shipTo  背景発注の納品先
     * @return void 挿入または何もしない。途中状態なら例外
     */
    private function seedBackgroundIfNeeded(Supplier $supplier, ShipTo $shipTo): void
    {
        $existing = PurchaseOrder::query()
            ->where('code', 'like', self::BACKGROUND_CODE_PREFIX.'%')
            ->count();

        if ($existing === self::BUNDLE_COUNT) {
            $this->command?->info('背景の約1万件は既にあるので、測定用5明細だけ作り直す。');

            return;
        }

        if ($existing !== 0) {
            throw new RuntimeException(
                '背景発注が '.$existing.' 件ある。'.self::BUNDLE_COUNT.' 件になるまで揃っていない。'
                .' 番号 '.self::BACKGROUND_CODE_PREFIX.' を消してから再実行する。'
            );
        }

        $this->command?->info('背景データ '.self::BUNDLE_COUNT.' セット（関連 '.self::BUNDLE_COUNT * self::ROWS_PER_BUNDLE.' 行）を入れる。');
        $this->seedBackground($supplier, $shipTo);
    }

    /**
     * 入荷済みの生機 2000 セットを、関連5表へまとめて入れる。
     *
     * 1セットは発注明細・開始実績・入荷明細・糸消費・引当を1行ずつ。開始分は入荷済みなので待ち一覧に出ない。
     *
     * @param  Supplier  $supplier  加工先
     * @param  ShipTo  $shipTo  納品先
     * @return void 挿入だけ行う
     */
    private function seedBackground(Supplier $supplier, ShipTo $shipTo): void
    {
        $greige = $this->firstOrCreateBackgroundGreige();
        $yarn = $this->firstOrCreateBackgroundYarn();
        $now = now();
        $supplierId = (int) $supplier->id;
        $shipToId = (int) $shipTo->id;
        $greigeId = (int) $greige->id;
        $yarnId = (int) $yarn->id;

        $orderRows = [];
        for ($i = 1; $i <= self::BUNDLE_COUNT; $i++) {
            $orderRows[] = [
                'code' => $this->backgroundCode($i),
                'type' => PurchaseOrderType::GREIGE,
                'status' => PurchaseOrderStatus::RECEIVED,
                'supplier_id' => $supplierId,
                'ship_to_id' => $shipToId,
                'order_id' => null,
                'order_date' => '2026-12-01',
                'due_date' => '2026-12-20',
                'arrival_memo' => 'NF-03背景。入荷済み。待ちに出ない',
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }
        $this->insertChunked('purchase_orders', $orderRows);

        $orderIdsByCode = DB::table('purchase_orders')
            ->where('code', 'like', self::BACKGROUND_CODE_PREFIX.'%')
            ->orderBy('code')
            ->pluck('id', 'code');

        $lineRows = [];
        $startRows = [];
        $allocationRows = [];
        for ($i = 1; $i <= self::BUNDLE_COUNT; $i++) {
            $orderId = (int) $orderIdsByCode[$this->backgroundCode($i)];
            $lineRows[] = [
                'purchase_order_id' => $orderId,
                'line_no' => 1,
                'material_id' => null,
                'greige_id' => $greigeId,
                'product_id' => null,
                'qty_tan' => '4.00',
                'meters_per_tan' => 100,
                'received_qty_tan' => '4.00',
                'stage' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ];
            $startRows[] = [
                'request_id' => $this->backgroundRequestId($i),
                'purchase_order_id' => $orderId,
                'created_at' => $now,
                'updated_at' => $now,
            ];
            $allocationRows[] = [
                'purchase_order_id' => $orderId,
                'material_id' => $yarnId,
                'qty_kg' => '10.000',
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }
        $this->insertChunked('purchase_order_lines', $lineRows);
        $this->insertChunked('greige_production_starts', $startRows);
        $this->insertChunked('yarn_allocations', $allocationRows);

        $lineIdsByOrderId = DB::table('purchase_order_lines')
            ->whereIn('purchase_order_id', $orderIdsByCode->values()->all())
            ->pluck('id', 'purchase_order_id');
        $startIdsByOrderId = DB::table('greige_production_starts')
            ->whereIn('purchase_order_id', $orderIdsByCode->values()->all())
            ->pluck('id', 'purchase_order_id');

        $startLineRows = [];
        $receivingRows = [];
        $movementRows = [];
        for ($i = 1; $i <= self::BUNDLE_COUNT; $i++) {
            $orderId = (int) $orderIdsByCode[$this->backgroundCode($i)];
            $lineId = (int) $lineIdsByOrderId[$orderId];
            $startId = (int) $startIdsByOrderId[$orderId];
            $startLineRows[] = [
                'greige_production_start_id' => $startId,
                'purchase_order_line_id' => $lineId,
                'qty_tan' => '4.00',
                'created_at' => $now,
                'updated_at' => $now,
            ];
            $receivingRows[] = [
                'code' => sprintf('RCV-NFB-%06d', $i),
                'received_date' => '2026-12-01',
                'note' => 'NF-03背景',
                'created_at' => $now,
                'updated_at' => $now,
            ];
            $movementRows[] = [
                'material_id' => $yarnId,
                'movement_type' => YarnMovementType::CONSUMPTION,
                'qty_kg' => '-10.000',
                'reference_type' => YarnMovementReference::GREIGE_PRODUCTION_START,
                'reference_id' => $startId,
                'movement_date' => '2026-12-01',
                'note' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }
        $this->insertChunked('greige_production_start_lines', $startLineRows);
        $this->insertChunked('receivings', $receivingRows);
        $this->insertChunked('yarn_stock_movements', $movementRows);

        $receivingIdsByCode = DB::table('receivings')
            ->where('code', 'like', 'RCV-NFB-%')
            ->orderBy('code')
            ->pluck('id', 'code');

        $receivingLineRows = [];
        for ($i = 1; $i <= self::BUNDLE_COUNT; $i++) {
            $orderId = (int) $orderIdsByCode[$this->backgroundCode($i)];
            $receivingLineRows[] = [
                'receiving_id' => (int) $receivingIdsByCode[sprintf('RCV-NFB-%06d', $i)],
                'purchase_order_line_id' => (int) $lineIdsByOrderId[$orderId],
                'line_no' => 1,
                'qty_tan' => '4.00',
                'qty_m' => 400,
                'qty_kg' => '0.000',
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }
        $this->insertChunked('receiving_lines', $receivingLineRows);
    }

    /**
     * 測定用の開始5発注と入荷5発注を消してから、未使用の状態で作り直す。
     *
     * 前回の開始・入荷が残った発注は使わない、という仕様のための作り直しである。
     *
     * @param  Supplier  $supplier  加工先
     * @param  ShipTo  $shipTo  納品先
     * @return void 削除と作成だけ行う
     */
    private function resetMeasurementTargets(Supplier $supplier, ShipTo $shipTo): void
    {
        $this->deleteMeasurementTargets();
        $this->createStartMeasurementOrders($supplier, $shipTo);
        $this->createReceivingMeasurementOrders($supplier, $shipTo);
    }

    /**
     * 測定用発注とその関連行・品番を消す。背景の PO-NFB- は触らない。
     *
     * @return void 削除だけ行う
     */
    private function deleteMeasurementTargets(): void
    {
        $orders = PurchaseOrder::query()
            ->where(function ($query): void {
                $query->where('code', 'like', self::START_CODE_PREFIX.'%')
                    ->orWhere('code', 'like', self::RECEIVING_CODE_PREFIX.'%');
            })
            ->get();

        $orderIds = $orders->pluck('id')->all();
        $lineIds = PurchaseOrderLine::query()
            ->whereIn('purchase_order_id', $orderIds)
            ->pluck('id')
            ->all();
        $greigeIds = PurchaseOrderLine::query()
            ->whereIn('purchase_order_id', $orderIds)
            ->whereNotNull('greige_id')
            ->pluck('greige_id')
            ->all();
        $startIds = GreigeProductionStart::query()
            ->whereIn('purchase_order_id', $orderIds)
            ->pluck('id')
            ->all();
        $receivingIds = ReceivingLine::query()
            ->whereIn('purchase_order_line_id', $lineIds)
            ->pluck('receiving_id')
            ->unique()
            ->all();
        $yarnSkus = [];
        for ($i = 1; $i <= self::MEASUREMENT_RUNS; $i++) {
            $yarnSkus[] = 'Y-NFS-'.$i;
            $yarnSkus[] = 'Y-NFR-'.$i;
        }
        $yarnIds = Material::query()->whereIn('sku', $yarnSkus)->pluck('id')->all();
        $receivingLineIds = ReceivingLine::query()
            ->whereIn('purchase_order_line_id', $lineIds)
            ->pluck('id')
            ->all();

        ProductRoll::query()->whereIn('receiving_line_id', $receivingLineIds)->delete();
        GreigeRoll::query()->whereIn('receiving_line_id', $receivingLineIds)->delete();
        YarnStockMovement::query()
            ->where('reference_type', YarnMovementReference::GREIGE_PRODUCTION_START)
            ->whereIn('reference_id', $startIds)
            ->delete();
        YarnStockMovement::query()->whereIn('material_id', $yarnIds)->delete();
        YarnAllocation::query()->whereIn('purchase_order_id', $orderIds)->delete();
        ReceivingLine::query()->whereIn('purchase_order_line_id', $lineIds)->delete();
        Receiving::query()->whereIn('id', $receivingIds)->delete();
        GreigeProductionStartLine::query()->whereIn('greige_production_start_id', $startIds)->delete();
        GreigeProductionStart::query()->whereIn('id', $startIds)->delete();
        PurchaseOrderLine::query()->whereIn('id', $lineIds)->delete();
        PurchaseOrder::query()->whereIn('id', $orderIds)->delete();

        $recipeIds = GreigeRecipe::query()->whereIn('greige_id', $greigeIds)->pluck('id')->all();
        GreigeRecipeLine::query()->whereIn('greige_recipe_id', $recipeIds)->delete();
        GreigeRecipe::query()->whereIn('id', $recipeIds)->delete();
        Greige::query()->whereIn('id', $greigeIds)->forceDelete();
        $this->forceDeleteLeftoverMeasurementGreiges();
        Material::query()->whereIn('id', $yarnIds)->delete();
    }

    /**
     * 発注から外れた測定用生機が残っていれば消す。同じ品番で作り直すためである。
     *
     * @return void 削除だけ行う
     */
    private function forceDeleteLeftoverMeasurementGreiges(): void
    {
        $ids = Greige::withTrashed()
            ->where(function ($query): void {
                $query->where('sku', 'like', 'KB-NFS-%')
                    ->orWhere('sku', 'like', 'KB-NFR-%');
            })
            ->pluck('id')
            ->all();
        $recipeIds = GreigeRecipe::query()->whereIn('greige_id', $ids)->pluck('id')->all();
        GreigeRecipeLine::query()->whereIn('greige_recipe_id', $recipeIds)->delete();
        GreigeRecipe::query()->whereIn('id', $recipeIds)->delete();
        Greige::withTrashed()->whereIn('id', $ids)->forceDelete();
    }

    /**
     * NF-03-01 用に、未開始の5明細発注を測定回数分作る。
     *
     * 品番は5つとも別。長さ 40。レシピは糸1種類 qty_per_m 0.2000、ロス率 0.2500。
     * 糸在庫と引当は発注ごとに 100.000 kg。同じ糸にすると2回目が不足になる。
     *
     * @param  Supplier  $supplier  加工先
     * @param  ShipTo  $shipTo  納品先
     * @return void 作成だけ行う
     */
    private function createStartMeasurementOrders(Supplier $supplier, ShipTo $shipTo): void
    {
        for ($run = 1; $run <= self::MEASUREMENT_RUNS; $run++) {
            $lines = [];
            for ($lineNo = 1; $lineNo <= 5; $lineNo++) {
                $lines[] = [
                    'sku' => 'KB-NFS-'.$run.$lineNo,
                    'qty_tan' => '10.00',
                    'meters' => 40,
                ];
            }
            $order = $this->createGreigeOrder(
                $supplier,
                $shipTo,
                self::START_CODE_PREFIX.$run,
                $lines,
                'NF-03-01 測定'.$run.'回目。5明細を各1.00で開始'
            );
            $yarn = $this->createYarn('Y-NFS-'.$run, '性能開始用糸'.$run);
            foreach ($order->lines as $line) {
                $this->attachRecipe($line->greige, $yarn, 0.2000, 0.2500);
            }
            YarnStockMovementRecorder::recordAdjustment(
                (int) $yarn->id,
                100.000,
                '2026-12-01',
                'NF-03-01 測定用在庫 '.$yarn->sku,
            );
            YarnAllocation::query()->create([
                'purchase_order_id' => $order->id,
                'material_id' => $yarn->id,
                'qty_kg' => 100.000,
            ]);
        }
    }

    /**
     * NF-03-02 用に、開始 4.00・入荷なしの5明細発注を測定回数分作る。
     *
     * 開始の印は明細ごとに別。長さ 100。入荷可能は各 4.00 反。
     *
     * @param  Supplier  $supplier  加工先
     * @param  ShipTo  $shipTo  納品先
     * @return void 作成だけ行う
     */
    private function createReceivingMeasurementOrders(Supplier $supplier, ShipTo $shipTo): void
    {
        for ($run = 1; $run <= self::MEASUREMENT_RUNS; $run++) {
            $lines = [];
            for ($lineNo = 1; $lineNo <= 5; $lineNo++) {
                $lines[] = [
                    'sku' => 'KB-NFR-'.$run.$lineNo,
                    'qty_tan' => '10.00',
                    'meters' => 100,
                ];
            }
            $order = $this->createGreigeOrder(
                $supplier,
                $shipTo,
                self::RECEIVING_CODE_PREFIX.$run,
                $lines,
                'NF-03-02 測定'.$run.'回目。5明細を各1.00で入荷'
            );
            foreach ($order->lines as $line) {
                $this->addStart($order, $line, '4.00');
            }
            $this->enableRemainingProductionStart($order, 'Y-NFR-'.$run, '性能入荷用糸'.$run);
        }
    }

    /**
     * 背景用の生機マスタを1件返す。無ければ作る。
     *
     * @return Greige 背景明細が共有する生機
     */
    private function firstOrCreateBackgroundGreige(): Greige
    {
        $existing = Greige::query()->where('sku', 'KB-NF-BG')->first();
        if ($existing !== null) {
            return $existing;
        }

        return Greige::query()->create([
            'sku' => 'KB-NF-BG',
            'name' => '性能測定背景生機',
            'category' => '生地',
            'unit' => '反',
            'meters_per_tan' => 100,
        ]);
    }

    /**
     * 背景用の糸マスタを1件返す。無ければ作る。
     *
     * @return Material 背景の消費・引当が共有する糸
     */
    private function firstOrCreateBackgroundYarn(): Material
    {
        $existing = Material::query()->where('sku', 'Y-NF-BG')->first();
        if ($existing !== null) {
            return $existing;
        }

        return $this->createYarn('Y-NF-BG', '性能測定背景糸');
    }

    /**
     * 生機発注と明細を保存する。
     *
     * @param  Supplier  $supplier  加工先
     * @param  ShipTo  $shipTo  納品先
     * @param  string  $code  発注番号（30文字以内）
     * @param  list<array{sku: string, qty_tan: string, meters: int}>  $lines  明細
     * @param  string  $memo  一覧で見分け用のメモ
     * @return PurchaseOrder 明細と生機を読み込んだ発注
     */
    private function createGreigeOrder(
        Supplier $supplier,
        ShipTo $shipTo,
        string $code,
        array $lines,
        string $memo,
    ): PurchaseOrder {
        $order = PurchaseOrder::query()->create([
            'code' => $code,
            'type' => PurchaseOrderType::GREIGE,
            'status' => PurchaseOrderStatus::ORDERED,
            'supplier_id' => $supplier->id,
            'ship_to_id' => $shipTo->id,
            'order_date' => '2026-12-01',
            'due_date' => '2026-12-20',
            'arrival_memo' => $memo,
        ]);

        foreach ($lines as $index => $line) {
            $greige = Greige::query()->create([
                'sku' => $line['sku'],
                'name' => '性能測定用生機',
                'category' => '生地',
                'unit' => '反',
                'meters_per_tan' => $line['meters'],
            ]);
            PurchaseOrderLine::query()->create([
                'purchase_order_id' => $order->id,
                'line_no' => $index + 1,
                'greige_id' => $greige->id,
                'qty_tan' => $line['qty_tan'],
                'meters_per_tan' => $line['meters'],
                'received_qty_tan' => '0.00',
            ]);
        }

        return $order->fresh(['lines.greige']);
    }

    /**
     * 糸マスタを1件作る。
     *
     * @param  string  $sku  糸品番
     * @param  string  $name  表示名
     * @return Material 保存した糸
     */
    private function createYarn(string $sku, string $name): Material
    {
        return Material::query()->create([
            'sku' => $sku,
            'type' => Material::TYPE_YARN,
            'name' => $name,
            'unit' => 'kg',
        ]);
    }

    /**
     * 生機へレシピを付ける。
     *
     * @param  Greige|null  $greige  明細の生機
     * @param  Material  $yarn  糸
     * @param  float  $qtyPerM  1mあたりkg
     * @param  float  $lossRate  ロス率
     * @return void 行の追加だけ行う
     */
    private function attachRecipe(?Greige $greige, Material $yarn, float $qtyPerM, float $lossRate): void
    {
        if ($greige === null) {
            return;
        }

        $recipe = GreigeRecipe::query()->create([
            'greige_id' => $greige->id,
            'loss_rate' => $lossRate,
            'weaving_cost' => 100,
        ]);
        GreigeRecipeLine::query()->create([
            'greige_recipe_id' => $recipe->id,
            'material_id' => $yarn->id,
            'qty_per_m' => $qtyPerM,
        ]);
    }

    /**
     * 開始実績を1件足す。印は毎回新しくする。
     *
     * @param  PurchaseOrder  $order  対象発注
     * @param  PurchaseOrderLine  $line  明細
     * @param  string  $qtyTan  今回開始
     * @return void 行の追加だけ行う
     */
    private function addStart(PurchaseOrder $order, PurchaseOrderLine $line, string $qtyTan): void
    {
        $start = GreigeProductionStart::query()->create([
            'request_id' => (string) Str::uuid(),
            'purchase_order_id' => $order->id,
        ]);
        GreigeProductionStartLine::query()->create([
            'greige_production_start_id' => $start->id,
            'purchase_order_line_id' => $line->id,
            'qty_tan' => $qtyTan,
        ]);
    }

    /**
     * 渡した行を、一定件数ずつまとめて挿入する。
     *
     * @param  string  $table  表名
     * @param  list<array<string, mixed>>  $rows  挿入する行
     * @return void 挿入だけ行う
     */
    private function insertChunked(string $table, array $rows): void
    {
        foreach (array_chunk($rows, self::CHUNK_SIZE) as $chunk) {
            DB::table($table)->insert($chunk);
        }
    }

    /**
     * 背景発注の番号を返す。
     *
     * @param  int  $index  1 から BUNDLE_COUNT
     * @return string 例 PO-NFB-000001
     */
    private function backgroundCode(int $index): string
    {
        return sprintf(self::BACKGROUND_CODE_PREFIX.'%06d', $index);
    }

    /**
     * 背景の開始印を、36文字の一意な値で返す。
     *
     * @param  int  $index  1 から BUNDLE_COUNT
     * @return string request_id 列用（36文字）
     */
    private function backgroundRequestId(int $index): string
    {
        return sprintf('%08d-0000-4000-8000-%012d', $index, $index);
    }

    /**
     * 発注番号と、関連5表の件数をコンソールに出す。
     *
     * @return void 表示だけ
     */
    private function printGuide(): void
    {
        $lineCount = (int) PurchaseOrderLine::query()->count();
        $startLineCount = (int) GreigeProductionStartLine::query()->count();
        $receivingLineCount = (int) ReceivingLine::query()->count();
        $movementCount = (int) YarnStockMovement::query()->count();
        $allocationCount = (int) YarnAllocation::query()->count();
        $relatedTotal = $lineCount + $startLineCount + $receivingLineCount + $movementCount + $allocationCount;
        $backgroundRelated = self::BUNDLE_COUNT * self::ROWS_PER_BUNDLE;

        $this->command?->info('性能測定用データ（検証用 portfolio_verify）');
        $this->command?->info('背景セット '.$this->formatInt(self::BUNDLE_COUNT).'（関連5表 '.$this->formatInt($backgroundRelated).' 行）');
        $this->command?->info(
            '関連5表の現在件数 発注明細 '.$this->formatInt($lineCount)
            .' / 開始実績 '.$this->formatInt($startLineCount)
            .' / 入荷明細 '.$this->formatInt($receivingLineCount)
            .' / 糸の増減 '.$this->formatInt($movementCount)
            .' / 引当 '.$this->formatInt($allocationCount)
            .' / 合計 '.$this->formatInt($relatedTotal)
        );
        $this->command?->info('NF-03-01 開始（未使用の発注を1回ずつ）');
        for ($run = 1; $run <= self::MEASUREMENT_RUNS; $run++) {
            $this->command?->info('  '.self::START_CODE_PREFIX.$run.' | '.$run.'回目 | 5明細を各1.00で生産開始登録');
        }
        $this->command?->info('NF-03-02 入荷（未使用の発注を1回ずつ）');
        for ($run = 1; $run <= self::MEASUREMENT_RUNS; $run++) {
            $this->command?->info('  '.self::RECEIVING_CODE_PREFIX.$run.' | '.$run.'回目 | 5明細を各1.00で入荷を登録');
        }
        $this->command?->info('測定用だけ作り直すときは、同じコマンドをもう一度実行する。');
    }

    /**
     * 件数を3桁区切りの文字列にする。
     *
     * @param  int  $value  件数
     * @return string 表示用
     */
    private function formatInt(int $value): string
    {
        return number_format($value);
    }
}
