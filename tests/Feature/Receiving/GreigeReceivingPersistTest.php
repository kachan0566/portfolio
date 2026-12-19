<?php

namespace Tests\Feature\Receiving;

use App\Models\Inventory\GreigeRoll;
use App\Models\Master\Material;
use App\Models\Purchase\GreigeProductionStart;
use App\Models\Purchase\GreigeProductionStartLine;
use App\Models\Purchase\PurchaseOrder;
use App\Models\Purchase\PurchaseOrderLine;
use App\Models\Receiving\Receiving;
use App\Models\Receiving\ReceivingLine;
use App\Models\Yarn\YarnAllocation;
use App\Models\Yarn\YarnStockMovement;
use App\Support\Purchase\PurchaseOrderStatus;
use App\Support\Purchase\PurchaseOrderType;
use App\Support\Yarn\YarnInventory;
use App\Support\Yarn\YarnMovementReference;
use App\Support\Yarn\YarnMovementType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Purchase\PreparesGreigeProductionStartOrders;
use Tests\TestCase;

/**
 * 生機入荷の保存結果（納品1回・実測・累計・状態・糸を動かさない・成功／失敗）を確認する。
 */
class GreigeReceivingPersistTest extends TestCase
{
    use RefreshDatabase;
    use PreparesGreigeProductionStartOrders;
    use AssertsGreigeReceivingSpec;

    /**
     * S3-03-01: 納品1回と選んだ明細の実績を残す。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_records_one_receiving_and_selected_lines_only(): void
    {
        $single = $this->makeGreigeOrder();
        $this->addStartQty($single, $single->lines[0], '4.00');
        $this->post(route('receivings.store'), $this->greigeStoreBody($single, $single->lines[0], 1.00))
            ->assertRedirect(route('receivings.index'));

        $first = Receiving::query()->orderBy('id')->first();
        $this->assertNotNull($first);
        $this->assertSame('2026-12-18', $first->received_date->format('Y-m-d'));
        $this->assertSame(1, ReceivingLine::query()->where('receiving_id', $first->id)->count());
        $this->assertSame(1, ReceivingLine::query()->where('purchase_order_line_id', $single->lines[0]->id)->count());

        $bundle = $this->makeActualsBundle(
            '44444444-4444-4444-4444-444444444444',
            '55555555-5555-5555-5555-555555555555',
            '66666666-6666-6666-6666-666666666666',
        );
        $lineA = $bundle->lines[0];
        $lineB = $bundle->lines[1];
        $lineC = $bundle->lines[2];
        $this->post(route('receivings.store'), $this->actualsBundleBody($bundle, selectedC: false))
            ->assertRedirect(route('receivings.index'));

        $latest = Receiving::query()->orderByDesc('id')->first();
        $this->assertNotNull($latest);
        $this->assertNotSame((int) $first->id, (int) $latest->id);
        $this->assertSame('2026-12-18', $latest->received_date->format('Y-m-d'));
        $this->assertSame(2, ReceivingLine::query()->where('receiving_id', $latest->id)->count());
        $this->assertSame(1, ReceivingLine::query()->where('receiving_id', $latest->id)->where('purchase_order_line_id', $lineA->id)->count());
        $this->assertSame(1, ReceivingLine::query()->where('receiving_id', $latest->id)->where('purchase_order_line_id', $lineB->id)->count());
        $this->assertSame(0, ReceivingLine::query()->where('purchase_order_line_id', $lineC->id)->count());
    }

    /**
     * S3-03-02: 今回の反数・実測mを明細ごとに保存・集計する。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_saves_actual_meters_per_line_without_overwriting_with_standard(): void
    {
        $order = $this->makeActualsBundle();
        $lineA = $order->lines[0];
        $lineB = $order->lines[1];

        $this->post(route('receivings.store'), $this->actualsBundleBody($order, selectedC: false))
            ->assertRedirect(route('receivings.index'));

        $receivingA = ReceivingLine::query()->where('purchase_order_line_id', $lineA->id)->first();
        $receivingB = ReceivingLine::query()->where('purchase_order_line_id', $lineB->id)->first();
        $this->assertNotNull($receivingA);
        $this->assertNotNull($receivingB);
        $this->assertEqualsWithDelta(0.50, (float) $receivingA->qty_tan, 0.0001);
        $this->assertEqualsWithDelta(57.00, (float) $receivingA->qty_m, 0.0001);
        $this->assertEqualsWithDelta(0.25, (float) $receivingB->qty_tan, 0.0001);
        $this->assertEqualsWithDelta(31.00, (float) $receivingB->qty_m, 0.0001);

        $rollsA = GreigeRoll::query()->where('receiving_line_id', $receivingA->id)->orderBy('id')->get();
        $this->assertCount(2, $rollsA);
        $this->assertEqualsWithDelta(38.00, (float) $rollsA[0]->actual_qty_m, 0.0001);
        $this->assertEqualsWithDelta(19.00, (float) $rollsA[1]->actual_qty_m, 0.0001);
        $rollsB = GreigeRoll::query()->where('receiving_line_id', $receivingB->id)->get();
        $this->assertCount(1, $rollsB);
        $this->assertEqualsWithDelta(31.00, (float) $rollsB[0]->actual_qty_m, 0.0001);
        $this->assertNotEquals(50.00, (float) $receivingA->qty_m);
        $this->assertNotEquals(25.00, (float) $receivingB->qty_m);
    }

    /**
     * S3-03-03: 分割入荷では発注明細の累計に今回分だけを反映する。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_split_receiving_adds_only_this_attempt_to_line_totals(): void
    {
        $order = $this->makeOrder(PurchaseOrderType::GREIGE, PurchaseOrderStatus::ORDERED, [
            ['qty_tan' => '10.00'],
            ['qty_tan' => '8.00'],
        ]);
        $lineA = $order->lines[0];
        $lineB = $order->lines[1];
        $lineA->update(['meters_per_tan' => 40]);
        $this->addStartQty($order, $lineA, '6.00');

        $past = Receiving::query()->create([
            'code' => 'RC-PAST-001',
            'received_date' => '2026-12-01',
        ]);
        $pastLine = ReceivingLine::query()->create([
            'receiving_id' => $past->id,
            'purchase_order_line_id' => $lineA->id,
            'line_no' => 1,
            'qty_tan' => 2.00,
            'qty_m' => 80.00,
            'qty_kg' => 0,
        ]);
        GreigeRoll::query()->create([
            'code' => 'KB-PAST-01',
            'greige_id' => $lineA->greige_id,
            'purchase_order_id' => $order->id,
            'receiving_line_id' => $pastLine->id,
            'tan_qty' => 2.00,
            'actual_qty_m' => 80.00,
            'nominal_meters' => 40,
            'status' => GreigeRoll::STATUS_IN_STOCK,
            'received_date' => '2026-12-01',
        ]);
        $lineA->update(['received_qty_tan' => 2.00, 'received_qty_m' => 80.00]);
        $pastId = (int) $past->id;
        $pastLineId = (int) $pastLine->id;

        $this->post(
            route('receivings.store'),
            $this->greigeStoreBody($order, $lineA->fresh(), 4.00, null, 160.0, true),
        )->assertRedirect(route('receivings.index'));

        $freshA = PurchaseOrderLine::query()->findOrFail($lineA->id);
        $this->assertEqualsWithDelta(6.00, (float) $freshA->received_qty_tan, 0.0001);
        $this->assertEqualsWithDelta(240.00, (float) $freshA->received_qty_m, 0.0001);
        $this->assertEqualsWithDelta(10.00, (float) $freshA->qty_tan, 0.0001);
        $unchangedPast = Receiving::query()->findOrFail($pastId);
        $unchangedPastLine = ReceivingLine::query()->findOrFail($pastLineId);
        $this->assertSame('RC-PAST-001', $unchangedPast->code);
        $this->assertEqualsWithDelta(2.00, (float) $unchangedPastLine->qty_tan, 0.0001);
        $this->assertEqualsWithDelta(80.00, (float) $unchangedPastLine->qty_m, 0.0001);
        $this->assertSame(0, ReceivingLine::query()->where('purchase_order_line_id', $lineB->id)->count());
    }

    /**
     * S3-03-04: 発注の入荷状態を入荷実績から更新する。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_updates_purchase_order_status_from_received_qty(): void
    {
        $partial = $this->makeGreigeOrder();
        $this->addStartQty($partial, $partial->lines[0], '4.00');
        $this->post(route('receivings.store'), $this->greigeStoreBody($partial, $partial->lines[0], 4.00))
            ->assertRedirect(route('receivings.index'));
        $this->assertSame(
            PurchaseOrderStatus::PARTIAL,
            PurchaseOrder::query()->findOrFail($partial->id)->status
        );

        $complete = $this->makeOrder(PurchaseOrderType::GREIGE, PurchaseOrderStatus::ORDERED, [
            ['qty_tan' => '4.00'],
        ]);
        $this->addStartQty($complete, $complete->lines[0], '4.00', self::REQUEST_ID_Q);
        $this->post(route('receivings.store'), $this->greigeStoreBody($complete, $complete->lines[0], 4.00))
            ->assertRedirect(route('receivings.index'));
        $this->assertSame(
            PurchaseOrderStatus::RECEIVED,
            PurchaseOrder::query()->findOrFail($complete->id)->status
        );
    }

    /**
     * S3-03-05: 生機が入荷しても糸と開始実績を変えない。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_greige_receiving_does_not_change_yarn_or_start_actuals(): void
    {
        $order = $this->makeGreigeOrder();
        $line = $order->lines[0];
        $this->addStartQty($order, $line, '4.00');
        $start = GreigeProductionStart::query()->where('purchase_order_id', $order->id)->firstOrFail();
        $startLine = GreigeProductionStartLine::query()
            ->where('greige_production_start_id', $start->id)
            ->firstOrFail();
        $yarn = Material::query()->create([
            'sku' => 'Y-S3-03-05',
            'type' => Material::TYPE_YARN,
            'name' => 'テスト糸',
            'unit' => 'kg',
        ]);
        $consumption = YarnStockMovement::query()->create([
            'material_id' => $yarn->id,
            'movement_type' => YarnMovementType::CONSUMPTION,
            'qty_kg' => -5.000,
            'reference_type' => YarnMovementReference::GREIGE_PRODUCTION_START,
            'reference_id' => $start->id,
            'movement_date' => '2026-12-16',
        ]);
        $allocation = YarnAllocation::query()->create([
            'purchase_order_id' => $order->id,
            'material_id' => $yarn->id,
            'qty_kg' => 5.000,
        ]);
        $stockBefore = YarnInventory::effectiveStockKg((int) $yarn->id);
        $movementCount = YarnStockMovement::query()->count();

        $this->post(route('receivings.store'), $this->greigeStoreBody($order, $line, 1.00))
            ->assertRedirect(route('receivings.index'));

        $this->assertSame($movementCount, YarnStockMovement::query()->count());
        $freshConsumption = YarnStockMovement::query()->findOrFail($consumption->id);
        $this->assertEqualsWithDelta(-5.000, (float) $freshConsumption->qty_kg, 0.0001);
        $this->assertEqualsWithDelta($stockBefore, YarnInventory::effectiveStockKg((int) $yarn->id), 0.0001);
        $freshAllocation = YarnAllocation::query()->findOrFail($allocation->id);
        $this->assertEqualsWithDelta(5.000, (float) $freshAllocation->qty_kg, 0.0001);
        $this->assertSame((int) $start->id, (int) GreigeProductionStart::query()->findOrFail($start->id)->id);
        $this->assertEqualsWithDelta(
            4.00,
            (float) GreigeProductionStartLine::query()->findOrFail($startLine->id)->qty_tan,
            0.0001
        );
    }

    /**
     * S3-03-06: 保存できた場合だけ成功を伝える。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_success_message_includes_receiving_code(): void
    {
        $order = $this->makeGreigeOrder();
        $this->addStartQty($order, $order->lines[0], '4.00');

        $response = $this->post(
            route('receivings.store'),
            $this->greigeStoreBody($order, $order->lines[0], 1.00),
        );
        $response->assertRedirect(route('receivings.index'));
        $code = (string) Receiving::query()->orderByDesc('id')->value('code');
        $this->assertNotSame('', $code);
        $response->assertSessionHas('success');
        $this->assertStringContainsString($code, (string) session('success'));
        $this->assertNotAbd((string) session('success'));
    }

    /**
     * S3-03-07: 反映できない場合は成功扱いにしない。途中まで書いた内容は残さない。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_mid_persist_failure_is_not_treated_as_success(): void
    {
        $order = $this->makeActualsBundle();
        $before = $this->receivingDataSnapshot();
        $reachedFailPoint = false;
        ReceivingLine::creating(function () use (&$reachedFailPoint) {
            static $count = 0;
            $count++;
            if ($count === 2) {
                $reachedFailPoint = true;
                throw new \RuntimeException('test: stop after the first receiving line');
            }
        });

        try {
            $response = $this->from(route('receivings.create', ['type' => PurchaseOrderType::GREIGE]))
                ->post(route('receivings.store'), $this->actualsBundleBody($order, selectedC: false));
        } finally {
            ReceivingLine::getEventDispatcher()->forget('eloquent.creating: '.ReceivingLine::class);
        }

        $this->assertTrue($reachedFailPoint, '1明細を書いたあとの失敗位置に到達していない');
        $response->assertSessionMissing('success');
        $response->assertSessionHas('error');
        $error = (string) session('error');
        $this->assertStringNotContainsString('入荷する明細行を1行以上', $error);
        $this->assertStringNotContainsString(self::A_HEADER, $error);
        $this->assertStringNotContainsString(self::B_MESSAGE, $error);
        $this->assertStringNotContainsString(self::D_HEADER, $error);
        $this->assertSame($before, $this->receivingDataSnapshot());
    }

    /**
     * 仕様の「実測の一括」を返す。
     *
     * @param  string  $idA  明細Aの開始の印
     * @param  string  $idB  明細Bの開始の印
     * @param  string  $idC  明細Cの開始の印
     * @return PurchaseOrder  明細と生機マスタを読み込んだ発注
     */
    private function makeActualsBundle(
        string $idA = self::REQUEST_ID_P,
        string $idB = self::REQUEST_ID_Q,
        string $idC = self::REQUEST_ID_R,
    ): PurchaseOrder {
        $order = $this->makeOrder(PurchaseOrderType::GREIGE, PurchaseOrderStatus::ORDERED, [
            ['qty_tan' => '10.00'],
            ['qty_tan' => '8.00'],
            ['qty_tan' => '5.00'],
        ]);
        $this->addStartQty($order, $order->lines[0], '4.00', $idA);
        $this->addStartQty($order, $order->lines[1], '2.00', $idB);
        $this->addStartQty($order, $order->lines[2], '1.00', $idC);

        return $order->fresh(['lines.greige']);
    }

    /**
     * 実測の一括を画面と同じ entries で送る。
     *
     * @param  PurchaseOrder  $order  実測の一括の発注
     * @param  bool  $selectedC  明細Cを選ぶか
     * @return array<string, mixed>  receivings.store へ送る本体
     */
    private function actualsBundleBody(PurchaseOrder $order, bool $selectedC): array
    {
        $lineA = $order->lines[0];
        $lineB = $order->lines[1];
        $lineC = $order->lines[2];
        $body = $this->greigeStoreBody($order, $lineA, 0.50, [
            ['tan_qty' => 0.25, 'actual_qty_m' => 38],
            ['tan_qty' => 0.25, 'actual_qty_m' => 19],
        ], 57.0);
        $body['entries'][] = $this->greigeStoreBody($order, $lineB, 0.25, [
            ['tan_qty' => 0.25, 'actual_qty_m' => 31],
        ], 31.0)['entries'][0];
        $body['entries'][] = $this->greigeStoreBody($order, $lineC, 1.00, selected: $selectedC)['entries'][0];

        return $body;
    }
}
