<?php

namespace Tests\Feature\Purchase;

use App\Models\Master\Greige;
use App\Models\Master\Material;
use App\Models\Recipe\GreigeRecipe;
use App\Models\Recipe\GreigeRecipeLine;
use App\Services\Purchase\GreigeProductionStartRegistrar;
use App\Support\Purchase\PurchaseOrderStatus;
use App\Support\Purchase\PurchaseOrderType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * 生産開始の必要量計算を、register を通さず独立して呼ぶ。
 *
 * 見るのは糸ごとの必要kg。表には書かない。
 */
class GreigeProductionStartYarnRequirementsTest extends TestCase
{
    use RefreshDatabase;
    use PreparesGreigeProductionStartOrders;

    /**
     * S2-04-01: 今回分・発注明細の長さ・ロスで計算する。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_calculates_required_kg_from_this_start_line_length_and_loss(): void
    {
        $order = $this->makeGreigeOrder();
        $line = $order->lines[0];
        $this->addStartQty($order, $line, '3.00');
        $line->meters_per_tan = 40;
        $line->save();
        $line->greige->meters_per_tan = 100;
        $line->greige->save();

        $yarn = $this->createYarn();
        $this->attachRecipe($line->greige, 0.2500, [
            ['material' => $yarn, 'qty_per_m' => 0.2000],
        ]);

        $result = (new GreigeProductionStartRegistrar)->yarnRequirementsForLines([
            [
                'purchase_order_line_id' => (int) $line->id,
                'qty_tan' => '0.50',
            ],
        ]);

        $this->assertSame('ok', $result['kind']);
        $this->assertCount(1, $result['required_kg_by_material_id']);
        $this->assertEqualsWithDelta(5.000, $result['required_kg_by_material_id'][$yarn->id], 0.0001);
        $this->assertNotEquals(12.500, $result['required_kg_by_material_id'][$yarn->id]);
    }

    /**
     * S2-04-02: 選んだ明細だけを糸ごとに合算し、最後に丸める。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_sums_selected_lines_per_yarn_then_rounds(): void
    {
        $order = $this->makeOrder(PurchaseOrderType::GREIGE, PurchaseOrderStatus::ORDERED, [
            ['qty_tan' => '10.00'],
            ['qty_tan' => '8.00'],
            ['qty_tan' => '5.00'],
        ]);
        $lineA = $order->lines[0];
        $lineB = $order->lines[1];
        $lineC = $order->lines[2];
        foreach ([$lineA, $lineB, $lineC] as $line) {
            $line->meters_per_tan = 40;
            $line->save();
        }

        $yarnX = $this->createYarn('Y-X-');
        $yarnY = $this->createYarn('Y-Y-');
        $this->attachRecipe($lineA->greige, 0.0008, [
            ['material' => $yarnX, 'qty_per_m' => 0.0500],
            ['material' => $yarnY, 'qty_per_m' => 0.0800],
        ]);
        $this->attachRecipe($lineB->greige, 0.0008, [
            ['material' => $yarnX, 'qty_per_m' => 0.0500],
        ]);
        $this->attachRecipe($lineC->greige, 0.0008, [
            ['material' => $yarnX, 'qty_per_m' => 0.0500],
        ]);

        $result = (new GreigeProductionStartRegistrar)->yarnRequirementsForLines([
            [
                'purchase_order_line_id' => (int) $lineA->id,
                'qty_tan' => '0.25',
            ],
            [
                'purchase_order_line_id' => (int) $lineB->id,
                'qty_tan' => '0.25',
            ],
        ]);

        $this->assertSame('ok', $result['kind']);
        $required = $result['required_kg_by_material_id'];
        $this->assertCount(2, $required);
        $this->assertEqualsWithDelta(1.001, $required[$yarnX->id], 0.0001);
        $this->assertNotEquals(1.000, $required[$yarnX->id]);
        $this->assertEqualsWithDelta(0.801, $required[$yarnY->id], 0.0001);
        $this->assertNotEquals(3.002, $required[$yarnX->id]);
    }

    /**
     * テスト用の糸マスタを1件作る。
     *
     * @param  string  $skuPrefix  SKU の先頭。呼び出しごとに別の値を足す
     * @return Material  保存した糸
     */
    private function createYarn(string $skuPrefix = 'Y-S2-'): Material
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
