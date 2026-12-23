<?php

namespace Tests\Feature\Purchase;

use App\Models\Master\Greige;
use App\Models\Master\Material;
use App\Models\Master\ShipTo;
use App\Models\Master\Supplier;
use App\Models\Purchase\GreigeProductionStart;
use App\Models\Purchase\GreigeProductionStartLine;
use App\Models\Purchase\PurchaseOrder;
use App\Models\Purchase\PurchaseOrderLine;
use App\Models\Recipe\GreigeRecipe;
use App\Models\Recipe\GreigeRecipeLine;
use App\Models\Receiving\ReceivingLine;
use App\Models\Yarn\YarnAllocation;
use App\Models\Yarn\YarnStockMovement;
use App\Services\Yarn\YarnStockMovementRecorder;
use App\Support\Master\ShipToType;
use App\Support\Purchase\PurchaseOrderStatus;
use App\Support\Purchase\PurchaseOrderType;
use Illuminate\Testing\TestResponse;

/**
 * スライス5「発注の維持」の共通準備とデータ比較。
 *
 * テスト仕様の「開始後の正式発注」「開始前の正式発注」「下書きの生機」と、
 * 操作前後で比べる項目を、入口ごとのテストから共通で使う。
 */
trait PreparesGreigePurchaseMaintenance
{
    use PreparesGreigeProductionStartOrders;

    private const A_HEADER = '入力内容に不備があります。今回の登録は全件中止されました。';

    private const B_MESSAGE = '糸在庫が不足しています';

    private const D_HEADER = '登録できませんでした。内容は変わっていません。もう一度「生産開始登録」を押してください。';

    /**
     * テスト仕様の「開始後の正式発注」を作る。
     *
     * @param  array{code?: string, greige_sku?: string, yarn_sku?: string, memo?: string, finish_date?: string}  $overrides  発注番号など上書き
     * @return array{order: PurchaseOrder, line: PurchaseOrderLine, yarn: Material, supplier_b: Supplier, ship_to_b: ShipTo}
     */
    private function makeStartedOfficialGreige(array $overrides = []): array
    {
        return $this->makeOfficialGreige(
            PurchaseOrderStatus::ORDERED,
            '60.000',
            true,
            $overrides,
        );
    }

    /**
     * テスト仕様の「開始前の正式発注」を作る。引当は 100.000 kg。
     *
     * @param  array{code?: string, greige_sku?: string, yarn_sku?: string, memo?: string, finish_date?: string}  $overrides  発注番号など上書き
     * @return array{order: PurchaseOrder, line: PurchaseOrderLine, yarn: Material, supplier_b: Supplier, ship_to_b: ShipTo}
     */
    private function makeUnstartedOfficialGreige(array $overrides = []): array
    {
        return $this->makeOfficialGreige(
            PurchaseOrderStatus::ORDERED,
            '100.000',
            false,
            $overrides,
        );
    }

    /**
     * テスト仕様の「下書きの生機」を作る。引当は 100.000 kg。開始実績は無い。
     *
     * @param  array{code?: string, greige_sku?: string, yarn_sku?: string}  $overrides  発注番号など上書き
     * @return array{order: PurchaseOrder, line: PurchaseOrderLine, yarn: Material, supplier_b: Supplier, ship_to_b: ShipTo}
     */
    private function makeDraftGreige(array $overrides = []): array
    {
        return $this->makeOfficialGreige(
            PurchaseOrderStatus::DRAFT,
            '100.000',
            false,
            $overrides,
        );
    }

    /**
     * S5-01-02 の一覧2発注を作る。対象は開始後、別発注は開始前。
     *
     * @return array{target: PurchaseOrder, other: PurchaseOrder}
     */
    private function makeListedS5Orders(): array
    {
        $target = $this->makeStartedOfficialGreige([
            'code' => 'PO-S5-001',
        ]);
        $other = $this->makeUnstartedOfficialGreige([
            'code' => 'PO-S5-002',
            'greige_sku' => 'G-S5-02',
            'yarn_sku' => 'Y-S5-02',
            'memo' => '別発注メモ',
            'finish_date' => '2026-12-15',
        ]);

        return [
            'target' => $target['order'],
            'other' => $other['order'],
        ];
    }

    /**
     * 生機1明細とレシピ・糸引当・別の依頼先出荷先を作る。
     *
     * @param  string  $status  発注状態
     * @param  string  $allocationKg  引当 kg
     * @param  bool  $started  開始実績 4.00 と入荷 2.00 を付けるか
     * @param  array{code?: string, greige_sku?: string, yarn_sku?: string, memo?: string, finish_date?: string}  $overrides  上書き
     * @return array{order: PurchaseOrder, line: PurchaseOrderLine, yarn: Material, supplier_b: Supplier, ship_to_b: ShipTo}
     */
    private function makeOfficialGreige(
        string $status,
        string $allocationKg,
        bool $started,
        array $overrides = [],
    ): array {
        $supplier = Supplier::query()->firstOrCreate(
            ['name' => 'テスト加工場', 'type' => 'weaving'],
        );
        $shipTo = ShipTo::query()->firstOrCreate(
            ['name' => 'テスト納品先', 'type' => ShipToType::DYEING],
        );
        $supplierB = Supplier::query()->firstOrCreate(
            ['name' => 'テスト加工場B', 'type' => 'weaving'],
        );
        $shipToB = ShipTo::query()->firstOrCreate(
            ['name' => 'テスト納品先B', 'type' => ShipToType::DYEING],
        );
        $greigeSku = $overrides['greige_sku'] ?? 'G-S5-01';
        $yarnSku = $overrides['yarn_sku'] ?? 'Y-S5-01';
        $greige = Greige::query()->firstOrCreate(
            ['sku' => $greigeSku],
            [
                'name' => 'テスト生機S5',
                'category' => '生地',
                'unit' => '反',
                'meters_per_tan' => 40,
            ],
        );
        $yarn = Material::query()->firstOrCreate(
            ['sku' => $yarnSku],
            [
                'type' => Material::TYPE_YARN,
                'name' => 'テスト糸S5',
                'unit' => 'kg',
            ],
        );
        $this->attachS5Recipe($greige, $yarn);
        YarnStockMovementRecorder::recordAdjustment((int) $yarn->id, 100.000, '2026-12-01');

        $order = PurchaseOrder::query()->create([
            'code' => $overrides['code'] ?? ('PO-S5-'.bin2hex(random_bytes(3))),
            'type' => PurchaseOrderType::GREIGE,
            'status' => $status,
            'supplier_id' => $supplier->id,
            'ship_to_id' => $shipTo->id,
            'order_date' => '2026-12-10',
            'due_date' => '2026-12-20',
            'arrival_memo' => $overrides['memo'] ?? '保存前メモ',
        ]);
        $line = PurchaseOrderLine::query()->create([
            'purchase_order_id' => $order->id,
            'line_no' => 1,
            'greige_id' => $greige->id,
            'qty_tan' => '10.00',
            'meters_per_tan' => 40,
            'received_qty_tan' => '0.00',
            'finish_date' => $overrides['finish_date'] ?? '2026-12-18',
        ]);
        YarnAllocation::query()->create([
            'purchase_order_id' => $order->id,
            'material_id' => $yarn->id,
            'qty_kg' => $allocationKg,
        ]);
        if ($started) {
            $this->addStartQty($order, $line, '4.00');
            $this->addReceivingQty($line, '2.00');
            $line->update(['received_qty_tan' => '2.00']);
        }

        return [
            'order' => $order->fresh(['lines.greige']),
            'line' => $line->fresh(),
            'yarn' => $yarn,
            'supplier_b' => $supplierB,
            'ship_to_b' => $shipToB,
        ];
    }

    /**
     * 仕様のレシピ（糸A 0.2000 kg/m、ロス率 0.2500）を、まだ無ければ付ける。
     *
     * @param  Greige  $greige  対象の生機
     * @param  Material  $yarn  糸A
     * @return void  既存があれば何もしない
     */
    private function attachS5Recipe(Greige $greige, Material $yarn): void
    {
        $recipe = GreigeRecipe::query()->firstOrCreate(
            ['greige_id' => $greige->id],
            [
                'loss_rate' => 0.2500,
                'weaving_cost' => 100,
            ],
        );
        if (GreigeRecipeLine::query()->where('greige_recipe_id', $recipe->id)->exists()) {
            return;
        }

        GreigeRecipeLine::query()->create([
            'greige_recipe_id' => $recipe->id,
            'material_id' => $yarn->id,
            'qty_per_m' => 0.2000,
        ]);
    }

    /**
     * 保存後の付随6項目を、編集の PUT 本文にする。
     *
     * @param  int  $supplierId  保存後の依頼先
     * @param  int  $shipToId  保存後の出荷先
     * @return array<string, mixed>  status は今の ordered のまま
     */
    private function ancillaryBody(int $supplierId, int $shipToId): array
    {
        return [
            'supplier_id' => $supplierId,
            'ship_to_id' => $shipToId,
            'order_date' => '2026-12-11',
            'due_date' => '2026-12-25',
            'finish_date' => '2026-12-22',
            'arrival_memo' => '保存後メモ',
            'status' => PurchaseOrderStatus::ORDERED,
        ];
    }

    /**
     * 付随6項目が保存後の値になっていることを確認する。
     *
     * @param  PurchaseOrder  $order  保存した発注
     * @param  array{supplier_b: Supplier, ship_to_b: ShipTo}  $prepared  保存後の依頼先・出荷先
     * @return void  違えば失敗させる
     */
    private function assertAncillarySaved(PurchaseOrder $order, array $prepared): void
    {
        $order->refresh()->load('lines');
        $this->assertSame($prepared['supplier_b']->id, (int) $order->supplier_id);
        $this->assertSame($prepared['ship_to_b']->id, (int) $order->ship_to_id);
        $this->assertSame('2026-12-11', $order->order_date?->toDateString());
        $this->assertSame('2026-12-25', $order->due_date?->toDateString());
        $this->assertSame('2026-12-22', $order->primaryLine()?->finish_date?->toDateString());
        $this->assertSame('保存後メモ', $order->arrival_memo);
    }

    /**
     * 拒否として扱い、開始の A／B／D 文言が無いことを確認する。
     *
     * @param  TestResponse  $response  保存または取消の応答
     * @return void  成功扱いや A／B／D なら失敗させる
     */
    private function assertRejectedWithoutAbd(TestResponse $response): void
    {
        $response->assertSessionMissing('success');
        $errors = session('errors');
        $text = trim(implode(' ', [
            $errors !== null ? implode(' ', $errors->all()) : '',
            (string) session('error'),
        ]));
        $this->assertStringNotContainsString(self::A_HEADER, $text);
        $this->assertStringNotContainsString(self::B_MESSAGE, $text);
        $this->assertStringNotContainsString(self::D_HEADER, $text);
    }

    /**
     * データ比較のうち、付随以外が操作前のままであることを確認する。
     *
     * @param  array<string, mixed>  $before  操作前
     * @param  array<string, mixed>  $after  操作後
     * @return void  違えば失敗させる
     */
    private function assertProductionUnchanged(array $before, array $after): void
    {
        foreach ([
            'qty_tan',
            'greige_id',
            'stage',
            'allocation_id',
            'allocation_qty',
            'allocation_count',
            'start_count',
            'start_id',
            'start_qty',
            'receiving_id',
            'receiving_line_id',
            'receiving_count',
            'receiving_qty',
            'received_qty_tan',
            'movement_count',
            'movement_qty',
            'movement_ids',
        ] as $key) {
            $this->assertSame($before[$key], $after[$key], $key.' が変わっている');
        }
    }

    /**
     * 発注・明細・引当・開始・入荷・糸の記録を、比較用に取る。
     *
     * @param  PurchaseOrder  $order  対象発注
     * @return array<string, mixed>  件数と ID・数量
     */
    private function snapshot(PurchaseOrder $order): array
    {
        $order->refresh()->load('lines');
        $line = $order->primaryLine();
        $lineId = (int) ($line?->id ?? 0);
        $allocation = YarnAllocation::query()
            ->where('purchase_order_id', $order->id)
            ->orderBy('id')
            ->first();
        $start = GreigeProductionStart::query()
            ->where('purchase_order_id', $order->id)
            ->orderBy('id')
            ->first();
        $startLine = GreigeProductionStartLine::query()
            ->where('purchase_order_line_id', $lineId)
            ->orderBy('id')
            ->first();
        $receivingLine = ReceivingLine::query()
            ->where('purchase_order_line_id', $lineId)
            ->orderBy('id')
            ->first();
        $movements = YarnStockMovement::query()->orderBy('id')->get();

        return [
            'supplier_id' => (int) $order->supplier_id,
            'ship_to_id' => (int) $order->ship_to_id,
            'order_date' => $order->order_date?->toDateString(),
            'due_date' => $order->due_date?->toDateString(),
            'finish_date' => $line?->finish_date?->toDateString(),
            'arrival_memo' => (string) $order->arrival_memo,
            'status' => (string) $order->status,
            'qty_tan' => $line !== null ? (string) $line->qty_tan : null,
            'greige_id' => (int) ($line?->greige_id ?? 0),
            'stage' => $line?->stage,
            'allocation_id' => $allocation?->id,
            'allocation_qty' => $allocation !== null ? (string) $allocation->qty_kg : null,
            'allocation_count' => YarnAllocation::query()
                ->where('purchase_order_id', $order->id)
                ->count(),
            'start_count' => GreigeProductionStart::query()
                ->where('purchase_order_id', $order->id)
                ->count(),
            'start_id' => $start?->id,
            'start_qty' => $startLine !== null ? (string) $startLine->qty_tan : null,
            'receiving_id' => $receivingLine?->receiving_id,
            'receiving_line_id' => $receivingLine?->id,
            'receiving_count' => ReceivingLine::query()
                ->where('purchase_order_line_id', $lineId)
                ->count(),
            'receiving_qty' => $receivingLine !== null ? (string) $receivingLine->qty_tan : null,
            'received_qty_tan' => $line !== null ? (string) $line->received_qty_tan : null,
            'movement_count' => $movements->count(),
            'movement_qty' => (string) $movements->sum('qty_kg'),
            'movement_ids' => $movements->pluck('id')->all(),
        ];
    }
}
