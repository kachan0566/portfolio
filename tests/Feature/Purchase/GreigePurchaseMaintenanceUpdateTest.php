<?php

namespace Tests\Feature\Purchase;

use App\Models\Master\Greige;
use App\Models\Purchase\GreigeProductionStartLine;
use App\Models\Purchase\PurchaseOrderLine;
use App\Support\Purchase\PurchaseOrderStages;
use App\Support\Purchase\PurchaseOrderStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * 生機の編集保存が、開始後は付随だけ通し、禁止項目があれば全体を止めることを確認する。
 *
 * 順番2（update）。取消・正式化・一覧の保存はここでは見ない。
 */
class GreigePurchaseMaintenanceUpdateTest extends TestCase
{
    use RefreshDatabase;
    use PreparesGreigePurchaseMaintenance;

    /**
     * S5-01-01: 開始後の付随6項目を保存し、同じ状態は通し、引当は作り直さない。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_started_greige_saves_ancillary_without_rebuilding_allocations(): void
    {
        $prepared = $this->makeStartedOfficialGreige();
        $order = $prepared['order'];
        $before = $this->snapshot($order);

        $response = $this->from(route('purchases.edit', $order->id))
            ->put(route('purchases.update', $order->id), $this->ancillaryBody(
                $prepared['supplier_b']->id,
                $prepared['ship_to_b']->id,
            ));

        $response->assertSessionHasNoErrors();
        $response->assertRedirect(route('purchases.show', $order->id));
        $response->assertSessionHas('success');
        $this->assertAncillarySaved($order, $prepared);
        $after = $this->snapshot($order);
        $this->assertSame('60.000', $after['allocation_qty']);
        $this->assertSame(PurchaseOrderStatus::ORDERED, $after['status']);
        $this->assertProductionUnchanged($before, $after);
    }

    /**
     * S5-01-03: 明細の入荷予定日で失敗したら、ヘッダに書いた分も含めて戻す。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_started_greige_rolls_back_when_finish_date_cannot_save(): void
    {
        $prepared = $this->makeStartedOfficialGreige();
        $order = $prepared['order'];
        $before = $this->snapshot($order);
        $reachedFailPoint = false;
        PurchaseOrderLine::updating(function (PurchaseOrderLine $line) use (&$reachedFailPoint) {
            if ($line->isDirty('finish_date')) {
                $reachedFailPoint = true;
                throw new \RuntimeException('test: stop after header write');
            }
        });

        try {
            $response = $this->from(route('purchases.edit', $order->id))
                ->put(route('purchases.update', $order->id), $this->ancillaryBody(
                    $prepared['supplier_b']->id,
                    $prepared['ship_to_b']->id,
                ));
        } finally {
            PurchaseOrderLine::getEventDispatcher()->forget(
                'eloquent.updating: '.PurchaseOrderLine::class
            );
        }

        $this->assertTrue($reachedFailPoint, '入荷予定日を書く失敗位置に到達していない');
        $this->assertRejectedWithoutAbd($response);
        $response->assertValid(['finish_date', 'due_date', 'order_date']);
        $this->assertSame($before, $this->snapshot($order));
    }

    /**
     * S5-02-01: 数量または品番と付随を同時に送っても、どちらも保存しない。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_started_greige_rejects_qty_or_sku_with_ancillary(): void
    {
        $prepared = $this->makeStartedOfficialGreige();
        $order = $prepared['order'];
        $altGreige = Greige::query()->create([
            'sku' => 'G-S5-ALT',
            'name' => '別の生機',
            'category' => '生地',
            'unit' => '反',
            'meters_per_tan' => 40,
        ]);
        $before = $this->snapshot($order);
        $base = $this->ancillaryBody($prepared['supplier_b']->id, $prepared['ship_to_b']->id);

        $qtyResponse = $this->from(route('purchases.edit', $order->id))
            ->put(route('purchases.update', $order->id), array_merge($base, ['qty_tan' => '5.00']));
        $this->assertRejectedWithoutAbd($qtyResponse);
        $this->assertSame($before, $this->snapshot($order));
        $this->assertSame('10.00', $this->snapshot($order)['qty_tan']);

        $skuResponse = $this->from(route('purchases.edit', $order->id))
            ->put(route('purchases.update', $order->id), array_merge($base, [
                'greige_id' => $altGreige->id,
            ]));
        $this->assertRejectedWithoutAbd($skuResponse);
        $this->assertSame($before, $this->snapshot($order));
        $this->assertSame($before['greige_id'], $this->snapshot($order)['greige_id']);
    }

    /**
     * S5-02-03: 発注編集から開始済み数量の修正・取消を保存しない。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_started_greige_rejects_started_qty_change_from_edit(): void
    {
        $prepared = $this->makeStartedOfficialGreige();
        $order = $prepared['order'];
        $before = $this->snapshot($order);

        $html = $this->get(route('purchases.edit', $order->id))->assertOk()->getContent();
        $this->assertStringNotContainsString('name="started_qty_tan"', $html);
        $this->assertDoesNotMatchRegularExpression('/name=["\']started_qty/', $html);
        $this->assertFalse(Route::has('purchases.greige-production-start.update'));
        $this->assertFalse(Route::has('purchases.greige-production-start.destroy'));

        $response = $this->from(route('purchases.edit', $order->id))
            ->put(route('purchases.update', $order->id), array_merge(
                $this->ancillaryBody($prepared['supplier_b']->id, $prepared['ship_to_b']->id),
                ['started_qty_tan' => '0'],
            ));

        $this->assertRejectedWithoutAbd($response);
        $this->assertSame($before, $this->snapshot($order));
        $this->assertSame('4.00', $this->snapshot($order)['start_qty']);
        $this->assertSame(1, GreigeProductionStartLine::query()
            ->where('purchase_order_line_id', $prepared['line']->id)
            ->count());
    }

    /**
     * S5-03-02: 工程が来たら、開始後も開始前も付随を含めて保存しない。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_greige_rejects_manual_stage_with_ancillary(): void
    {
        $started = $this->makeStartedOfficialGreige();
        $startedBefore = $this->snapshot($started['order']);
        $startedBody = $this->ancillaryBody(
            $started['supplier_b']->id,
            $started['ship_to_b']->id,
        );

        $stageResponse = $this->from(route('purchases.edit', $started['order']->id))
            ->put(route('purchases.update', $started['order']->id), array_merge($startedBody, [
                'stage' => PurchaseOrderStages::GREIGE_WEAVING,
            ]));
        $this->assertRejectedWithoutAbd($stageResponse);
        $this->assertSame($startedBefore, $this->snapshot($started['order']));

        $lineStagesResponse = $this->from(route('purchases.edit', $started['order']->id))
            ->put(route('purchases.update', $started['order']->id), array_merge($startedBody, [
                'line_stages' => [
                    (string) $started['line']->id => PurchaseOrderStages::GREIGE_WEAVING,
                ],
            ]));
        $this->assertRejectedWithoutAbd($lineStagesResponse);
        $this->assertSame($startedBefore, $this->snapshot($started['order']));

        $unstarted = $this->makeUnstartedOfficialGreige();
        $unstartedBefore = $this->snapshot($unstarted['order']);
        $unstartedResponse = $this->from(route('purchases.edit', $unstarted['order']->id))
            ->put(route('purchases.update', $unstarted['order']->id), array_merge(
                $this->ancillaryBody($unstarted['supplier_b']->id, $unstarted['ship_to_b']->id),
                ['stage' => PurchaseOrderStages::GREIGE_WEAVING],
            ));
        $this->assertRejectedWithoutAbd($unstartedResponse);
        $this->assertSame($unstartedBefore, $this->snapshot($unstarted['order']));
        $this->assertNotSame(PurchaseOrderStages::GREIGE_WEAVING, $unstarted['line']->fresh()->stage);
    }

    /**
     * S5-03-03: 開始後に今と違う状態を送っても、状態も付随も保存しない。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_started_greige_rejects_status_change_with_ancillary(): void
    {
        $prepared = $this->makeStartedOfficialGreige();
        $order = $prepared['order'];
        $before = $this->snapshot($order);
        $base = $this->ancillaryBody($prepared['supplier_b']->id, $prepared['ship_to_b']->id);

        foreach ([PurchaseOrderStatus::CANCELLED, PurchaseOrderStatus::DRAFT] as $status) {
            $response = $this->from(route('purchases.edit', $order->id))
                ->put(route('purchases.update', $order->id), array_merge($base, [
                    'status' => $status,
                ]));
            $this->assertRejectedWithoutAbd($response);
            $this->assertSame($before, $this->snapshot($order));
            $this->assertSame(PurchaseOrderStatus::ORDERED, $this->snapshot($order)['status']);
        }
    }
}
