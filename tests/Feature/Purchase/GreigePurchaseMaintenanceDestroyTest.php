<?php

namespace Tests\Feature\Purchase;

use App\Models\Master\Material;
use App\Models\Purchase\PurchaseOrder;
use App\Models\Yarn\YarnAllocation;
use App\Support\Purchase\PurchaseOrderStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * 開始後の生機は取消できず、開始前は今どおり取り消せることを確認する。
 *
 * 順番3（destroy）。編集の保存・正式化・一覧の保存はここでは見ない。
 */
class GreigePurchaseMaintenanceDestroyTest extends TestCase
{
    use RefreshDatabase;
    use PreparesGreigePurchaseMaintenance;

    /**
     * S5-02-02: 開始後の発注取消を保存しない。画面にボタンが無くても DELETE は拒否する。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_started_greige_rejects_destroy_without_releasing_allocations(): void
    {
        $prepared = $this->makeStartedOfficialGreige();
        $order = $prepared['order'];
        $before = $this->snapshot($order);

        $editHtml = $this->from(route('purchases.show', $order->id))
            ->get(route('purchases.edit', $order->id))
            ->assertOk()
            ->getContent();
        $this->assertStringNotContainsString('name="_method" value="DELETE"', $editHtml);
        $this->assertStringNotContainsString('>キャンセル</button>', $editHtml);
        $this->assertStringContainsString('詳細に戻る', $editHtml);
        $this->assertStringContainsString(
            'href="'.e(route('purchases.show', $order->id)).'"',
            $editHtml
        );

        $response = $this->from(route('purchases.edit', $order->id))
            ->delete(route('purchases.destroy', $order->id));

        $this->assertRejectedWithoutAbd($response);
        $after = $this->snapshot($order);
        $this->assertSame($before, $after);
        $this->assertSame('60.000', $after['allocation_qty']);
        $this->assertSame(PurchaseOrderStatus::ORDERED, $after['status']);
        $this->assertSame('4.00', $after['start_qty']);
        $this->assertTrue(PurchaseOrder::query()->whereKey($order->id)->exists());
    }

    /**
     * 開始前の正式な生機は取り消し、対象発注の糸引当だけを解除する。
     *
     * R-05-02 の本確認はスライス5のあと。ここでは開始後制限が開始前取消を止めないことだけ見る。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_unstarted_greige_destroy_releases_only_target_allocations(): void
    {
        $target = $this->makeGreigeOrder();
        $other = $this->makeGreigeOrder();
        $yarn = Material::query()->create([
            'sku' => 'Y-R05-01-'.bin2hex(random_bytes(2)),
            'type' => Material::TYPE_YARN,
            'name' => 'テスト糸R05',
            'unit' => 'kg',
        ]);
        YarnAllocation::query()->create([
            'purchase_order_id' => $target->id,
            'material_id' => $yarn->id,
            'qty_kg' => '10.000',
        ]);
        $otherAllocation = YarnAllocation::query()->create([
            'purchase_order_id' => $other->id,
            'material_id' => $yarn->id,
            'qty_kg' => '2.000',
        ]);

        $response = $this->from(route('purchases.edit', $target->id))
            ->delete(route('purchases.destroy', $target->id));

        $response->assertSessionHas('success');
        $response->assertRedirect(route('purchases.index'));
        $this->assertSame(
            PurchaseOrderStatus::CANCELLED,
            (string) $target->fresh()->status
        );
        $this->assertTrue(PurchaseOrder::query()->whereKey($target->id)->exists());
        $this->assertSame(0, YarnAllocation::query()
            ->where('purchase_order_id', $target->id)
            ->count());
        $this->assertSame($otherAllocation->id, $otherAllocation->fresh()->id);
        $this->assertSame('2.000', (string) $otherAllocation->fresh()->qty_kg);
        $this->assertSame(
            PurchaseOrderStatus::ORDERED,
            (string) $other->fresh()->status
        );
    }
}
