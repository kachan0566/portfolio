<?php

namespace Tests\Feature\Purchase;

use App\Models\Master\Greige;
use App\Models\Master\Material;
use App\Models\Purchase\PurchaseOrder;
use App\Models\Recipe\GreigeRecipe;
use App\Models\Recipe\GreigeRecipeLine;
use App\Services\Yarn\YarnStockMovementRecorder;
use App\Support\Purchase\PurchaseOrderStatus;
use App\Support\Purchase\PurchaseOrderType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * 生機発注の材料不足表示が、未開始分の必要糸（開始と同じレシピ計算）で決まることを確認する。
 */
class GreigePurchaseMaterialShortageTest extends TestCase
{
    use RefreshDatabase;
    use PreparesGreigeProductionStartOrders;

    /**
     * 未開始の生機は、発注全体の必要糸で材料不足ありになる。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_unstarted_greige_shows_shortage_for_full_order_yarn(): void
    {
        $order = $this->makePreparedGreigeOrder();

        $show = $this->get(route('purchases.show', $order->id));
        $show->assertOk();
        $show->assertSee('材料が不足しています。', false);
        $show->assertSee('badge-rose">あり', false);

        $index = $this->get(route('purchases.index'));
        $index->assertOk();
        $index->assertSee('<span class="badge badge-rose">不足</span>', false);
    }

    /**
     * 全体の必要糸では足りなくても、未開始分だけなら足りるときは材料不足なし。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_partially_started_greige_uses_unstarted_yarn_only(): void
    {
        $order = $this->makePreparedGreigeOrder();
        $this->addStartQty($order, $order->lines[0], '8.00');

        $show = $this->get(route('purchases.show', $order->id));
        $show->assertOk();
        $show->assertDontSee('材料が不足しています。', false);
        $show->assertSee('badge-green">なし', false);

        $index = $this->get(route('purchases.index'));
        $index->assertOk();
        $index->assertDontSee('<span class="badge badge-rose">不足</span>', false);
    }

    /**
     * 全量開始済みなら、必要糸は 0 なので材料不足なし。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_fully_started_greige_shows_no_shortage(): void
    {
        $order = $this->makePreparedGreigeOrder();
        $this->addStartQty($order, $order->lines[0], '10.00');

        $show = $this->get(route('purchases.show', $order->id));
        $show->assertOk();
        $show->assertDontSee('材料が不足しています。', false);
        $show->assertSee('badge-green">なし', false);

        $index = $this->get(route('purchases.index'));
        $index->assertOk();
        $index->assertDontSee('<span class="badge badge-rose">不足</span>', false);
    }

    /**
     * 実在庫 20kg、必要は全体 80kg・未開始 2反なら 16kg の生機発注を作る。
     *
     * 10反 × 40m/反 × 0.2000kg/m = 80kg。開始 8反の残りは 16kg。
     *
     * @return PurchaseOrder  レシピと糸在庫つきの生機発注
     */
    private function makePreparedGreigeOrder(): PurchaseOrder
    {
        $order = $this->makeOrder(PurchaseOrderType::GREIGE, PurchaseOrderStatus::ORDERED, [
            ['qty_tan' => '10.00'],
        ]);
        $line = $order->lines[0];
        $line->meters_per_tan = 40;
        $line->save();

        $yarn = $this->createYarn();
        $this->attachRecipe($line->greige, 0.0, [
            ['material' => $yarn, 'qty_per_m' => 0.2000],
        ]);
        YarnStockMovementRecorder::recordAdjustment((int) $yarn->id, 20.000, '2026-12-01');

        return $order->fresh(['lines.greige']);
    }

    /**
     * テスト用の糸マスタを1件作る。
     *
     * @param  string  $skuPrefix  SKU の先頭。呼び出しごとに別の値を足す
     * @return Material  保存した糸
     */
    private function createYarn(string $skuPrefix = 'Y-MS-'): Material
    {
        return Material::query()->create([
            'sku' => $skuPrefix.bin2hex(random_bytes(3)),
            'type' => Material::TYPE_YARN,
            'name' => 'テスト糸',
            'unit' => 'kg',
        ]);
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
