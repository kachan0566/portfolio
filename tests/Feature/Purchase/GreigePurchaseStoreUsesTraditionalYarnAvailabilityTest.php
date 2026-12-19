<?php

namespace Tests\Feature\Purchase;

use App\Models\Master\Greige;
use App\Models\Master\Material;
use App\Models\Master\ShipTo;
use App\Models\Master\Supplier;
use App\Models\Purchase\PurchaseOrder;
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
 * 新規の生機発注が、現在庫だけではなく発注残込みの利用可能量で判定されることを確認する。
 *
 * R-03-01。生産開始の「現在庫だけ」判定は使わない。
 */
class GreigePurchaseStoreUsesTraditionalYarnAvailabilityTest extends TestCase
{
    use RefreshDatabase;
    use PreparesGreigeProductionStartOrders;

    /** 今回登録する生機品番 */
    private const GREIGE_SKU = 'G-R03-01';

    /** 必要糸の品番 */
    private const YARN_SKU = 'Y-R03-01';

    /**
     * R-03-01: 現在庫だけでは不足しても、発注残を含めて足りれば新規登録できる。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_store_succeeds_when_available_including_on_order_covers_need(): void
    {
        $prepared = $this->makeOnOrderEnough10Kg();
        $otherAllocationId = (int) $prepared['other_allocation']->id;

        $response = $this->post(route('purchases.store'), [
            'type' => PurchaseOrderType::GREIGE,
            'supplier_id' => $prepared['supplier']->id,
            'ship_to_id' => $prepared['ship_to']->id,
            'greige_sku' => self::GREIGE_SKU,
            'qty_tan' => 1.00,
            'order_date' => '2026-12-01',
            'due_date' => '2026-12-20',
            'save_action' => 'ordered',
        ]);

        $response->assertSessionHasNoErrors();
        $response->assertRedirect();
        $this->assertFalse(
            session('errors')?->has('lines') ?? false,
            '糸不足で拒否されないこと',
        );

        $created = PurchaseOrder::query()
            ->where('type', PurchaseOrderType::GREIGE)
            ->where('id', '!=', $prepared['other_order']->id)
            ->whereHas('lines.greige', fn ($query) => $query->where('sku', self::GREIGE_SKU))
            ->first();
        $this->assertNotNull($created);
        $this->assertSame(PurchaseOrderStatus::ORDERED, $created->status);
        $created->load('lines.greige');
        $this->assertCount(1, $created->lines);
        $this->assertSame(self::GREIGE_SKU, $created->lines[0]->greige?->sku);
        $this->assertEqualsWithDelta(1.00, (float) $created->lines[0]->qty_tan, 0.001);

        $newAllocation = YarnAllocation::query()
            ->where('purchase_order_id', $created->id)
            ->where('material_id', $prepared['yarn']->id)
            ->first();
        $this->assertNotNull($newAllocation);
        $this->assertEqualsWithDelta(10.000, (float) $newAllocation->qty_kg, 0.0001);

        $otherFresh = YarnAllocation::query()->find($otherAllocationId);
        $this->assertNotNull($otherFresh);
        $this->assertSame($otherAllocationId, (int) $otherFresh->id);
        $this->assertEqualsWithDelta(2.000, (float) $otherFresh->qty_kg, 0.0001);
        $this->assertSame((int) $prepared['other_order']->id, (int) $otherFresh->purchase_order_id);
    }

    /**
     * 仕様の「発注残込みで足りる10kg」を返す。シーダーの発注は使わない。
     *
     * 現在庫 6kg、未入荷の糸発注残 8kg、別発注の引当 2kg。必要 10kg なら従来判定では足りる。
     *
     * @return array{
     *     yarn: Material,
     *     greige: Greige,
     *     supplier: Supplier,
     *     ship_to: ShipTo,
     *     other_order: PurchaseOrder,
     *     other_allocation: YarnAllocation
     * }
     */
    private function makeOnOrderEnough10Kg(): array
    {
        $yarn = Material::query()->create([
            'sku' => self::YARN_SKU,
            'type' => Material::TYPE_YARN,
            'name' => 'テスト糸',
            'unit' => 'kg',
        ]);
        $greige = Greige::query()->create([
            'sku' => self::GREIGE_SKU,
            'name' => 'テスト生機',
            'category' => '生地',
            'unit' => '反',
            'meters_per_tan' => 40,
        ]);
        $this->attachRecipe($greige, 0.2500, [
            ['material' => $yarn, 'qty_per_m' => 0.2000],
        ]);

        YarnStockMovementRecorder::recordAdjustment((int) $yarn->id, 6.000, '2026-12-01');

        $yarnOrder = $this->makeYarnRemainingKg($yarn, 8.000);
        $this->assertNotNull($yarnOrder);

        $otherOrder = $this->makeGreigeOrder();
        $otherAllocation = YarnAllocation::query()->create([
            'purchase_order_id' => $otherOrder->id,
            'material_id' => $yarn->id,
            'qty_kg' => 2.000,
        ]);

        $supplier = Supplier::query()->create([
            'name' => 'テスト加工場',
            'type' => 'weaving',
        ]);
        $shipTo = ShipTo::query()->create([
            'name' => 'テスト納品先',
            'type' => ShipToType::DYEING,
        ]);

        return [
            'yarn' => $yarn,
            'greige' => $greige,
            'supplier' => $supplier,
            'ship_to' => $shipTo,
            'other_order' => $otherOrder,
            'other_allocation' => $otherAllocation,
        ];
    }

    /**
     * 指定糸の未入荷発注残を持つ糸発注を作る。
     *
     * @param  Material  $yarn  対象の糸
     * @param  float  $qtyKg  発注 kg。入荷済みは 0
     * @return PurchaseOrder  明細を読み込んだ糸発注
     */
    private function makeYarnRemainingKg(Material $yarn, float $qtyKg): PurchaseOrder
    {
        $order = $this->makeOrder(PurchaseOrderType::YARN, PurchaseOrderStatus::ORDERED, [
            ['qty_tan' => '0.00'],
        ]);
        $order->lines[0]->update([
            'material_id' => $yarn->id,
            'qty_kg' => $qtyKg,
            'received_qty_kg' => 0,
            'qty_tan' => 0,
            'meters_per_tan' => null,
            'greige_id' => null,
        ]);

        return $order->fresh(['lines.material']);
    }

    /**
     * 生機にレシピと糸の行を付ける。
     *
     * @param  Greige  $greige  明細の生機
     * @param  float  $lossRate  ロス率
     * @param  list<array{material: Material, qty_per_m: float}>  $lines  糸と 1m あたり kg
     * @return GreigeRecipe  保存したレシピ
     */
    private function attachRecipe(Greige $greige, float $lossRate, array $lines): GreigeRecipe
    {
        $recipe = GreigeRecipe::query()->create([
            'greige_id' => $greige->id,
            'loss_rate' => $lossRate,
            'weaving_cost' => 100,
        ]);
        foreach ($lines as $line) {
            GreigeRecipeLine::query()->create([
                'greige_recipe_id' => $recipe->id,
                'material_id' => $line['material']->id,
                'qty_per_m' => $line['qty_per_m'],
            ]);
        }

        return $recipe;
    }
}
