<?php

namespace Tests\Feature\Purchase;

use App\Models\Master\Greige;
use App\Models\Master\Material;
use App\Models\Master\ShipTo;
use App\Models\Master\Supplier;
use App\Models\Purchase\GreigeProductionStart;
use App\Models\Purchase\PurchaseOrder;
use App\Models\Purchase\PurchaseOrderLine;
use App\Models\Recipe\GreigeRecipe;
use App\Models\Recipe\GreigeRecipeLine;
use App\Models\Yarn\YarnAllocation;
use App\Services\Yarn\YarnStockMovementRecorder;
use App\Support\Master\ShipToType;
use App\Support\Purchase\PurchaseOrderStatus;
use App\Support\Purchase\PurchaseOrderType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * 開始前の生機は、開始後の制限を足したあとも編集・取消できることを確認する。
 *
 * R-05-01・R-05-02。開始後の制限そのものはスライス5で見る。
 */
class GreigePurchaseUnstartedEditImpactTest extends TestCase
{
    use RefreshDatabase;
    use PreparesGreigeProductionStartOrders;

    /**
     * R-05-01: 開始前の正式な生機を編集し、対象の糸引当だけを作り直せる。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_unstarted_greige_edit_rebuilds_target_allocations(): void
    {
        $prepared = $this->makeUnstartedOfficialGreigePair();
        $order = $prepared['order'];
        $yarn = $prepared['yarn'];
        $targetAllocationId = $prepared['target_allocation']->id;
        $otherAllocation = $prepared['other_allocation'];

        $editHtml = $this->get(route('purchases.edit', $order->id))
            ->assertOk()
            ->getContent();
        $this->assertStringContainsString('>キャンセル</button>', $editHtml);
        $this->assertStringContainsString('詳細に戻る', $editHtml);

        $response = $this->from(route('purchases.edit', $order->id))
            ->put(route('purchases.update', $order->id), [
                'supplier_id' => $order->supplier_id,
                'ship_to_id' => $order->ship_to_id,
                'order_date' => $order->order_date?->toDateString(),
                'due_date' => '2026-12-25',
                'status' => PurchaseOrderStatus::ORDERED,
                'finish_date' => $order->primaryLine()?->finish_date?->toDateString(),
                'arrival_memo' => (string) $order->arrival_memo,
            ]);

        $response->assertSessionHasNoErrors();
        $response->assertRedirect(route('purchases.show', $order->id));
        $response->assertSessionHas('success');

        $order->refresh();
        $this->assertSame('2026-12-25', $order->due_date?->toDateString());
        $this->assertSame(PurchaseOrderStatus::ORDERED, (string) $order->status);

        $this->assertFalse(YarnAllocation::query()->whereKey($targetAllocationId)->exists());
        $rebuilt = YarnAllocation::query()
            ->where('purchase_order_id', $order->id)
            ->get();
        $this->assertCount(1, $rebuilt);
        $this->assertNotSame($targetAllocationId, $rebuilt[0]->id);
        $this->assertSame((int) $yarn->id, (int) $rebuilt[0]->material_id);
        $this->assertSame('10.000', (string) $rebuilt[0]->qty_kg);

        $otherAllocation->refresh();
        $this->assertSame($prepared['other_allocation']->id, $otherAllocation->id);
        $this->assertSame('2.000', (string) $otherAllocation->qty_kg);
        $this->assertSame(
            PurchaseOrderStatus::ORDERED,
            (string) $prepared['other_order']->fresh()->status
        );
        $this->assertSame(0, GreigeProductionStart::query()
            ->where('purchase_order_id', $order->id)
            ->count());
    }

    /**
     * R-05-02: 開始前の正式な生機を取り消し、対象発注の糸引当だけを解除できる。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_unstarted_greige_destroy_releases_only_target_allocations(): void
    {
        $prepared = $this->makeUnstartedOfficialGreigePair();
        $order = $prepared['order'];
        $otherAllocation = $prepared['other_allocation'];

        $editHtml = $this->from(route('purchases.show', $order->id))
            ->get(route('purchases.edit', $order->id))
            ->assertOk()
            ->getContent();
        $this->assertStringContainsString('name="_method" value="DELETE"', $editHtml);
        $this->assertStringContainsString('>キャンセル</button>', $editHtml);
        $this->assertStringContainsString('詳細に戻る', $editHtml);
        $this->assertStringContainsString(
            'href="'.e(route('purchases.show', $order->id)).'"',
            $editHtml
        );

        $response = $this->from(route('purchases.edit', $order->id))
            ->delete(route('purchases.destroy', $order->id));

        $response->assertSessionHas('success');
        $response->assertRedirect(route('purchases.index'));
        $this->assertTrue(PurchaseOrder::query()->whereKey($order->id)->exists());
        $this->assertSame(
            PurchaseOrderStatus::CANCELLED,
            (string) $order->fresh()->status
        );
        $this->assertSame(0, YarnAllocation::query()
            ->where('purchase_order_id', $order->id)
            ->count());
        $otherAllocation->refresh();
        $this->assertSame($prepared['other_allocation']->id, $otherAllocation->id);
        $this->assertSame('2.000', (string) $otherAllocation->qty_kg);
        $this->assertSame(
            PurchaseOrderStatus::ORDERED,
            (string) $prepared['other_order']->fresh()->status
        );
    }

    /**
     * 仕様の「開始前の正式発注」と、同じ糸の別発注引当を返す。
     *
     * 明細の m 数は 40（1.00 × 40）。無いと必要糸が 0 になり、編集で引当が消える。
     *
     * @return array{
     *     order: PurchaseOrder,
     *     other_order: PurchaseOrder,
     *     yarn: Material,
     *     target_allocation: YarnAllocation,
     *     other_allocation: YarnAllocation
     * }
     */
    private function makeUnstartedOfficialGreigePair(): array
    {
        $supplier = Supplier::query()->firstOrCreate(
            ['name' => 'テスト加工場', 'type' => 'weaving'],
        );
        $shipTo = ShipTo::query()->firstOrCreate(
            ['name' => 'テスト納品先', 'type' => ShipToType::DYEING],
        );
        $greige = Greige::query()->create([
            'sku' => 'G-R05-01',
            'name' => 'テスト生機R05',
            'category' => '生地',
            'unit' => '反',
            'meters_per_tan' => 40,
        ]);
        $yarn = Material::query()->create([
            'sku' => 'Y-R05-01',
            'type' => Material::TYPE_YARN,
            'name' => 'テスト糸R05',
            'unit' => 'kg',
        ]);
        $recipe = GreigeRecipe::query()->create([
            'greige_id' => $greige->id,
            'loss_rate' => 0.2500,
            'weaving_cost' => 100,
        ]);
        GreigeRecipeLine::query()->create([
            'greige_recipe_id' => $recipe->id,
            'material_id' => $yarn->id,
            'qty_per_m' => 0.2000,
        ]);
        YarnStockMovementRecorder::recordAdjustment((int) $yarn->id, 100.000, '2026-12-01');

        $order = PurchaseOrder::query()->create([
            'code' => 'PO-R05-01',
            'type' => PurchaseOrderType::GREIGE,
            'status' => PurchaseOrderStatus::ORDERED,
            'supplier_id' => $supplier->id,
            'ship_to_id' => $shipTo->id,
            'order_date' => '2026-12-10',
            'due_date' => '2026-12-20',
        ]);
        PurchaseOrderLine::query()->create([
            'purchase_order_id' => $order->id,
            'line_no' => 1,
            'greige_id' => $greige->id,
            'qty_tan' => '1.00',
            'qty_meters' => 40,
            'meters_per_tan' => 40,
            'received_qty_tan' => '0.00',
        ]);
        $targetAllocation = YarnAllocation::query()->create([
            'purchase_order_id' => $order->id,
            'material_id' => $yarn->id,
            'qty_kg' => '10.000',
        ]);

        $otherOrder = $this->makeGreigeOrder();
        $otherAllocation = YarnAllocation::query()->create([
            'purchase_order_id' => $otherOrder->id,
            'material_id' => $yarn->id,
            'qty_kg' => '2.000',
        ]);

        return [
            'order' => $order->fresh(['lines.greige']),
            'other_order' => $otherOrder,
            'yarn' => $yarn,
            'target_allocation' => $targetAllocation,
            'other_allocation' => $otherAllocation,
        ];
    }
}
