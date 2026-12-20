<?php

namespace Tests\Feature\Purchase;

use App\Models\Master\Greige;
use App\Models\Purchase\PurchaseOrder;
use App\Support\Purchase\PurchaseOrderStages;
use App\Support\Purchase\PurchaseOrderStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * IT5: 開始登録したあと、付随だけ直せ、禁止項目・工程は保存しないことを確認する。
 */
class GreigePurchaseMaintenanceAfterStartIntegrationTest extends TestCase
{
    use RefreshDatabase;
    use PreparesGreigePurchaseMaintenance;
    use PreparesGreigeIntegrationTests;

    /** 成功時の開始案内 */
    private const START_SUCCESS = '生産開始を登録しました。';

    /**
     * IT5-01: 開始したあと、付随だけ直せ、引当は作り直さない。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_after_start_post_ancillary_saves_without_rebuilding_allocations(): void
    {
        $prepared = $this->startUnstartedOfficial([
            'greige_sku' => 'G-IT5-01',
            'yarn_sku' => 'Y-IT5-01',
        ]);
        $order = $prepared['order'];
        $afterStart = $this->snapshot($order);
        $this->assertSame('60.000', $afterStart['allocation_qty']);
        $this->assertSame('4.00', $afterStart['start_qty']);

        $response = $this->from(route('purchases.edit', $order->id))
            ->put(route('purchases.update', $order->id), $this->ancillaryBody(
                $prepared['supplier_b']->id,
                $prepared['ship_to_b']->id,
            ));
        $response->assertSessionHasNoErrors();
        $response->assertRedirect(route('purchases.show', $order->id));
        $this->assertAncillarySaved($order, $prepared);
        $afterEdit = $this->snapshot($order);
        $this->assertSame($afterStart['allocation_id'], $afterEdit['allocation_id']);
        $this->assertSame('60.000', $afterEdit['allocation_qty']);
        $this->assertSame($afterStart['start_id'], $afterEdit['start_id']);
        $this->assertSame('4.00', $afterEdit['start_qty']);
        $this->assertSame(PurchaseOrderStatus::ORDERED, $afterEdit['status']);

        $listedTarget = $this->startUnstartedOfficial([
            'code' => 'PO-IT5-001',
            'greige_sku' => 'G-IT5-01B',
            'yarn_sku' => 'Y-IT5-01B',
        ]);
        $other = $this->makeUnstartedOfficialGreige([
            'code' => 'PO-IT5-002',
            'greige_sku' => 'G-IT5-02',
            'yarn_sku' => 'Y-IT5-02',
            'memo' => '別発注メモ',
            'finish_date' => '2026-12-15',
        ]);
        $listedAfterStart = $this->snapshot($listedTarget['order']);
        $otherBefore = $this->snapshot($other['order']);

        $patch = $this->from(route('purchases.index', ['code' => 'PO-IT5-001']))
            ->patch(route('purchases.patch-arrival', $listedTarget['order']->id), [
                'expected_arrival_date' => '2026-12-22',
                'arrival_memo' => '保存後メモ',
                'code' => 'PO-IT5-001',
            ]);
        $patch->assertSessionHasNoErrors();
        $listedAfter = $this->snapshot($listedTarget['order']);
        $this->assertSame('2026-12-22', $listedAfter['finish_date']);
        $this->assertSame('保存後メモ', $listedAfter['arrival_memo']);
        $this->assertSame('2026-12-20', $listedAfter['due_date']);
        $this->assertSame($listedAfterStart['supplier_id'], $listedAfter['supplier_id']);
        $this->assertSame($listedAfterStart['ship_to_id'], $listedAfter['ship_to_id']);
        $this->assertSame($listedAfterStart['order_date'], $listedAfter['order_date']);
        $this->assertSame('10.00', $listedAfter['qty_tan']);
        $this->assertSame($listedAfterStart['greige_id'], $listedAfter['greige_id']);
        $this->assertSame($listedAfterStart['allocation_id'], $listedAfter['allocation_id']);
        $this->assertSame('60.000', $listedAfter['allocation_qty']);
        $this->assertSame($otherBefore, $this->snapshot($other['order']));
    }

    /**
     * IT5-02: 開始したあと、数量・品番・取消は保存しない。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_after_start_post_rejects_qty_sku_and_destroy(): void
    {
        $qtyCase = $this->startUnstartedOfficial([
            'greige_sku' => 'G-IT5-02A',
            'yarn_sku' => 'Y-IT5-02A',
        ]);
        $qtyBefore = $this->snapshot($qtyCase['order']);
        $qtyBody = $this->ancillaryBody($qtyCase['supplier_b']->id, $qtyCase['ship_to_b']->id);
        $qtyResponse = $this->from(route('purchases.edit', $qtyCase['order']->id))
            ->put(route('purchases.update', $qtyCase['order']->id), array_merge($qtyBody, [
                'qty_tan' => '5.00',
            ]));
        $this->assertRejectedWithoutAbd($qtyResponse);
        $this->assertSame($qtyBefore, $this->snapshot($qtyCase['order']));
        $this->assertSame('10.00', $this->snapshot($qtyCase['order'])['qty_tan']);

        $skuCase = $this->startUnstartedOfficial([
            'greige_sku' => 'G-IT5-02B',
            'yarn_sku' => 'Y-IT5-02B',
        ]);
        $altGreige = Greige::query()->create([
            'sku' => 'G-IT5-ALT',
            'name' => '別の生機',
            'category' => '生地',
            'unit' => '反',
            'meters_per_tan' => 40,
        ]);
        $skuBefore = $this->snapshot($skuCase['order']);
        $skuBody = $this->ancillaryBody($skuCase['supplier_b']->id, $skuCase['ship_to_b']->id);
        $skuResponse = $this->from(route('purchases.edit', $skuCase['order']->id))
            ->put(route('purchases.update', $skuCase['order']->id), array_merge($skuBody, [
                'greige_id' => $altGreige->id,
            ]));
        $this->assertRejectedWithoutAbd($skuResponse);
        $this->assertSame($skuBefore, $this->snapshot($skuCase['order']));
        $this->assertSame($skuBefore['greige_id'], $this->snapshot($skuCase['order'])['greige_id']);

        $destroyCase = $this->startUnstartedOfficial([
            'greige_sku' => 'G-IT5-02C',
            'yarn_sku' => 'Y-IT5-02C',
        ]);
        $destroyBefore = $this->snapshot($destroyCase['order']);
        $destroyResponse = $this->from(route('purchases.edit', $destroyCase['order']->id))
            ->delete(route('purchases.destroy', $destroyCase['order']->id));
        $this->assertRejectedWithoutAbd($destroyResponse);
        $destroyAfter = $this->snapshot($destroyCase['order']);
        $this->assertSame($destroyBefore, $destroyAfter);
        $this->assertSame(PurchaseOrderStatus::ORDERED, $destroyAfter['status']);
        $this->assertSame('60.000', $destroyAfter['allocation_qty']);
        $this->assertSame('4.00', $destroyAfter['start_qty']);
        $this->assertTrue(PurchaseOrder::query()->whereKey($destroyCase['order']->id)->exists());
    }

    /**
     * IT5-03: 開始したあと、工程と状態を手で置けない。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_after_start_post_rejects_manual_stage_and_status(): void
    {
        $stageCase = $this->startUnstartedOfficial([
            'greige_sku' => 'G-IT5-03A',
            'yarn_sku' => 'Y-IT5-03A',
        ]);
        $stageBefore = $this->snapshot($stageCase['order']);
        $stageBody = $this->ancillaryBody($stageCase['supplier_b']->id, $stageCase['ship_to_b']->id);
        $stageResponse = $this->from(route('purchases.edit', $stageCase['order']->id))
            ->put(route('purchases.update', $stageCase['order']->id), array_merge($stageBody, [
                'stage' => PurchaseOrderStages::GREIGE_WEAVING,
            ]));
        $this->assertRejectedWithoutAbd($stageResponse);
        $this->assertSame($stageBefore, $this->snapshot($stageCase['order']));

        $lineStageCase = $this->startUnstartedOfficial([
            'greige_sku' => 'G-IT5-03B',
            'yarn_sku' => 'Y-IT5-03B',
        ]);
        $lineStageBefore = $this->snapshot($lineStageCase['order']);
        $lineStageBody = $this->ancillaryBody(
            $lineStageCase['supplier_b']->id,
            $lineStageCase['ship_to_b']->id,
        );
        $lineStageResponse = $this->from(route('purchases.edit', $lineStageCase['order']->id))
            ->put(route('purchases.update', $lineStageCase['order']->id), array_merge($lineStageBody, [
                'line_stages' => [
                    (string) $lineStageCase['line']->id => PurchaseOrderStages::GREIGE_WEAVING,
                ],
            ]));
        $this->assertRejectedWithoutAbd($lineStageResponse);
        $this->assertSame($lineStageBefore, $this->snapshot($lineStageCase['order']));

        $statusCase = $this->startUnstartedOfficial([
            'greige_sku' => 'G-IT5-03C',
            'yarn_sku' => 'Y-IT5-03C',
        ]);
        $statusBefore = $this->snapshot($statusCase['order']);
        $statusBody = $this->ancillaryBody($statusCase['supplier_b']->id, $statusCase['ship_to_b']->id);
        foreach ([PurchaseOrderStatus::CANCELLED, PurchaseOrderStatus::DRAFT] as $status) {
            $statusResponse = $this->from(route('purchases.edit', $statusCase['order']->id))
                ->put(route('purchases.update', $statusCase['order']->id), array_merge($statusBody, [
                    'status' => $status,
                ]));
            $this->assertRejectedWithoutAbd($statusResponse);
            $this->assertSame($statusBefore, $this->snapshot($statusCase['order']));
            $this->assertSame(PurchaseOrderStatus::ORDERED, $this->snapshot($statusCase['order'])['status']);
            $this->assertSame('4.00', $this->snapshot($statusCase['order'])['start_qty']);
        }
    }

    /**
     * 開始前の正式発注を作り、画面の印で 4.00 反開始する。
     *
     * @param  array{code?: string, greige_sku?: string, yarn_sku?: string}  $overrides  発注番号・品番
     * @return array{order: PurchaseOrder, line: \App\Models\Purchase\PurchaseOrderLine, yarn: \App\Models\Master\Material, supplier_b: \App\Models\Master\Supplier, ship_to_b: \App\Models\Master\ShipTo}
     */
    private function startUnstartedOfficial(array $overrides = []): array
    {
        $prepared = $this->makeUnstartedOfficialGreige($overrides);
        $line = $prepared['line'];
        $start = $this->startFromScreen($prepared['order'], [
            ['id' => (int) $line->id, 'qty' => '4.00', 'selected' => true],
        ]);
        $start['response']->assertRedirect(route('purchases.show', $prepared['order']->id));
        $start['response']->assertSessionHas('success', self::START_SUCCESS);
        $prepared['order'] = $prepared['order']->fresh(['lines.greige']);
        $prepared['line'] = $prepared['order']->lines->first();

        return $prepared;
    }
}
