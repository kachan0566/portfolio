<?php

namespace Tests\Feature\Purchase;

use App\Models\Master\ShipTo;
use App\Models\Master\Supplier;
use App\Models\Purchase\GreigeProductionStart;
use App\Models\Purchase\GreigeProductionStartLine;
use App\Models\Purchase\PurchaseOrder;
use App\Models\Purchase\PurchaseOrderLine;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * 生機生産開始のモデルが、対応する表へ保存し、つながった行を読み戻せることを確認する。
 *
 * 画面と登録処理は使わない。開始登録と実績はモデルで保存する。
 */
class GreigeProductionStartModelTest extends TestCase
{
    use RefreshDatabase;

    /** 開始登録Pの印 */
    private const REQUEST_ID_P = '11111111-1111-1111-1111-111111111111';

    /** 開始登録Qの印 */
    private const REQUEST_ID_Q = '22222222-2222-2222-2222-222222222222';

    /**
     * 開始登録Pと明細Aの実績を保存し、表の値と一致することを確認する。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_models_save_and_read_back_the_start_and_line(): void
    {
        $line = $this->insertPurchaseOrderLineA();

        $start = GreigeProductionStart::query()->create([
            'request_id' => self::REQUEST_ID_P,
            'purchase_order_id' => $line->purchase_order_id,
        ]);
        $savedStart = GreigeProductionStart::query()->findOrFail($start->id);

        $this->assertSame('greige_production_starts', $savedStart->getTable());
        $this->assertSame(1, GreigeProductionStart::query()->count());
        $this->assertSame(self::REQUEST_ID_P, $savedStart->request_id);
        $this->assertSame($line->purchase_order_id, $savedStart->purchase_order_id);

        $startLine = GreigeProductionStartLine::query()->create([
            'greige_production_start_id' => $savedStart->id,
            'purchase_order_line_id' => $line->id,
            'qty_tan' => '1.25',
        ]);
        $savedLine = GreigeProductionStartLine::query()->findOrFail($startLine->id);

        $this->assertSame('greige_production_start_lines', $savedLine->getTable());
        $this->assertSame(1, GreigeProductionStartLine::query()->count());
        $this->assertSame($savedStart->id, $savedLine->greige_production_start_id);
        $this->assertSame($line->id, $savedLine->purchase_order_line_id);
        $this->assertSame('1.25', $savedLine->qty_tan);
    }

    /**
     * 開始登録Pから、その発注と、P自身の実績2件だけが得られることを確認する。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_start_returns_its_purchase_order_and_own_lines(): void
    {
        $prepared = $this->insertCommonPreparation();

        $purchaseOrder = $prepared['start_p']->purchaseOrder;
        $lines = $prepared['start_p']->lines()->orderBy('qty_tan')->get();

        $this->assertNotNull($purchaseOrder);
        $this->assertSame($prepared['purchase_order']->id, $purchaseOrder->id);
        $this->assertSame('PO-S1-001', $purchaseOrder->code);
        $this->assertSame(['1.25', '2.50'], $lines->pluck('qty_tan')->all());
        $this->assertSame(
            [$prepared['line_a']->id, $prepared['line_b']->id],
            $lines->pluck('purchase_order_line_id')->sort()->values()->all()
        );
    }

    /**
     * Pの明細Bの実績から、開始登録Pと発注明細Bが得られることを確認する。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_line_returns_its_start_and_purchase_order_line(): void
    {
        $prepared = $this->insertCommonPreparation();
        $lineB = GreigeProductionStartLine::query()->findOrFail($prepared['line_p_b']->id);

        $this->assertSame($prepared['start_p']->id, $lineB->start->id);
        $this->assertSame(self::REQUEST_ID_P, $lineB->start->request_id);
        $this->assertSame($prepared['line_b']->id, $lineB->purchaseOrderLine->id);
        $this->assertSame(2, $lineB->purchaseOrderLine->line_no);
    }

    /**
     * 発注明細Aを指定すると、PとQのAの実績だけが得られることを確認する。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_purchase_order_line_returns_only_its_start_lines(): void
    {
        $prepared = $this->insertCommonPreparation();

        $lines = GreigeProductionStartLine::query()
            ->where('purchase_order_line_id', $prepared['line_a']->id)
            ->orderBy('qty_tan')
            ->get();

        $this->assertSame(['1.25', '3.75'], $lines->pluck('qty_tan')->all());
        $this->assertSame(
            [$prepared['start_p']->id, $prepared['start_q']->id],
            $lines->pluck('greige_production_start_id')->sort()->values()->all()
        );
    }

    /**
     * 仕様の加工先・納品先・発注と、明細Aをモデルで作り、明細Aを返す。
     *
     * @return PurchaseOrderLine 行番号1の発注明細
     */
    private function insertPurchaseOrderLineA(): PurchaseOrderLine
    {
        $supplier = Supplier::query()->create([
            'name' => 'テスト加工場',
            'type' => 'weaving',
        ]);
        $shipTo = ShipTo::query()->create([
            'name' => 'テスト納品先',
            'type' => 'warehouse',
        ]);
        $purchaseOrder = PurchaseOrder::query()->create([
            'code' => 'PO-S1-001',
            'type' => 'greige',
            'status' => 'ordered',
            'supplier_id' => $supplier->id,
            'ship_to_id' => $shipTo->id,
            'order_date' => '2026-12-01',
            'due_date' => '2026-12-20',
        ]);

        return PurchaseOrderLine::query()->create([
            'purchase_order_id' => $purchaseOrder->id,
            'line_no' => 1,
        ]);
    }

    /**
     * 同じ発注に明細A・B、開始登録P（AとB）、開始登録Q（Aだけ）をモデルで作る。
     *
     * @return array{
     *     purchase_order: PurchaseOrder,
     *     line_a: PurchaseOrderLine,
     *     line_b: PurchaseOrderLine,
     *     start_p: GreigeProductionStart,
     *     start_q: GreigeProductionStart,
     *     line_p_b: GreigeProductionStartLine
     * } 取得テストで照合する行
     */
    private function insertCommonPreparation(): array
    {
        $lineA = $this->insertPurchaseOrderLineA();
        $purchaseOrder = $lineA->purchaseOrder;
        $this->assertNotNull($purchaseOrder);
        $lineB = PurchaseOrderLine::query()->create([
            'purchase_order_id' => $purchaseOrder->id,
            'line_no' => 2,
        ]);
        $startP = GreigeProductionStart::query()->create([
            'request_id' => self::REQUEST_ID_P,
            'purchase_order_id' => $purchaseOrder->id,
        ]);
        $startQ = GreigeProductionStart::query()->create([
            'request_id' => self::REQUEST_ID_Q,
            'purchase_order_id' => $purchaseOrder->id,
        ]);
        GreigeProductionStartLine::query()->create([
            'greige_production_start_id' => $startP->id,
            'purchase_order_line_id' => $lineA->id,
            'qty_tan' => '1.25',
        ]);
        $linePB = GreigeProductionStartLine::query()->create([
            'greige_production_start_id' => $startP->id,
            'purchase_order_line_id' => $lineB->id,
            'qty_tan' => '2.50',
        ]);
        GreigeProductionStartLine::query()->create([
            'greige_production_start_id' => $startQ->id,
            'purchase_order_line_id' => $lineA->id,
            'qty_tan' => '3.75',
        ]);

        return [
            'purchase_order' => $purchaseOrder,
            'line_a' => $lineA,
            'line_b' => $lineB,
            'start_p' => $startP,
            'start_q' => $startQ,
            'line_p_b' => $linePB,
        ];
    }
}
