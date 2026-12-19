<?php

namespace Tests\Feature\Purchase;

use App\Support\Purchase\PurchaseOrderStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * 一覧から開始後の入荷予定日とメモを保存し、引当は触らないことを確認する。
 *
 * 順番5（patchArrival）。編集の保存・取消・正式化はここでは見ない。
 */
class GreigePurchaseMaintenancePatchArrivalTest extends TestCase
{
    use RefreshDatabase;
    use PreparesGreigePurchaseMaintenance;

    /**
     * S5-01-02: 一覧から開始後の入荷予定日とメモを両方保存する。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_index_saves_started_greige_arrival_date_and_memo_without_allocations(): void
    {
        $listed = $this->makeListedS5Orders();
        $target = $listed['target'];
        $other = $listed['other'];
        $before = $this->snapshot($target);
        $otherBefore = $this->snapshot($other);

        $index = $this->get(route('purchases.index', ['code' => 'PO-S5-001']));
        $index->assertOk();
        $html = $index->getContent();
        $this->assertStringContainsString('name="expected_arrival_date"', $html);
        $this->assertStringContainsString('name="arrival_memo"', $html);
        $this->assertStringContainsString('<textarea', $html);
        $this->assertStringNotContainsString('type="hidden" name="arrival_memo"', $html);
        $this->assertStringNotContainsString('type="hidden" name="expected_arrival_date"', $html);
        $this->assertStringContainsString('PO-S5-001', $html);
        $this->assertStringNotContainsString('PO-S5-002', $html);

        $response = $this->from(route('purchases.index', ['code' => 'PO-S5-001']))
            ->patch(route('purchases.patch-arrival', $target->id), [
                'expected_arrival_date' => '2026-12-22',
                'arrival_memo' => '保存後メモ',
                'code' => 'PO-S5-001',
            ]);

        $response->assertSessionHasNoErrors();
        $response->assertRedirect(route('purchases.index', ['code' => 'PO-S5-001']));
        $response->assertSessionHas('success');

        $after = $this->snapshot($target);
        $this->assertSame('2026-12-22', $after['finish_date']);
        $this->assertSame('保存後メモ', $after['arrival_memo']);
        $this->assertSame('2026-12-20', $after['due_date']);
        $this->assertSame('2026-12-10', $after['order_date']);
        $this->assertSame($before['supplier_id'], $after['supplier_id']);
        $this->assertSame($before['ship_to_id'], $after['ship_to_id']);
        $this->assertSame(PurchaseOrderStatus::ORDERED, $after['status']);
        $this->assertSame('60.000', $after['allocation_qty']);
        $this->assertProductionUnchanged($before, $after);
        $this->assertSame($otherBefore, $this->snapshot($other));

        $reopened = $this->get(route('purchases.index', ['code' => 'PO-S5-001']));
        $reopened->assertOk();
        $reopened->assertSee('value="2026-12-22"', false);
        $reopened->assertSee('保存後メモ', false);
    }
}
