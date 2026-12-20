<?php

namespace Tests\Feature\Purchase;

use App\Models\Master\Material;
use App\Models\Master\Product;
use App\Models\Purchase\PurchaseOrder;
use App\Support\Purchase\PurchaseOrderStatus;
use App\Support\Purchase\PurchaseOrderType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * 糸・製品の編集画面に、生機向けの工程・状態の非表示がかからないことを確認する。
 *
 * R-11-01。生機の非表示そのものは S5-03-01。製品の工程保存は既存テストで見る。
 */
class YarnProductPurchaseEditImpactTest extends TestCase
{
    use RefreshDatabase;
    use PreparesGreigeProductionStartOrders;

    /**
     * R-11-01: 糸・製品の編集画面に状態の選択が残る。製品は工程の選択も残る。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_yarn_and_product_edit_keep_status_and_product_stage_selects(): void
    {
        $yarn = $this->makeYarnOrder('Y-R11-01', '100.000');
        $product = $this->makeProductOrder('FAB-R11-01', '2.00');

        $yarnHtml = $this->get(route('purchases.edit', $yarn->id))
            ->assertOk()
            ->getContent();
        $this->assertMatchesRegularExpression('/<select[^>]*name="status"/', $yarnHtml);
        $this->assertStringNotContainsString('type="hidden" name="status"', $yarnHtml);
        $this->assertStringNotContainsString('正式な発注にする', $yarnHtml);

        $productHtml = $this->get(route('purchases.edit', $product->id))
            ->assertOk()
            ->getContent();
        $this->assertMatchesRegularExpression('/<select[^>]*name="status"/', $productHtml);
        $this->assertStringNotContainsString('type="hidden" name="status"', $productHtml);
        $this->assertTrue(
            (bool) preg_match('/name="stage"|name="line_stages/', $productHtml),
            '製品の編集に工程の選択欄が無い'
        );
        $this->assertStringNotContainsString('正式な発注にする', $productHtml);
    }

    /**
     * 仕様の糸発注を返す。入荷実績は置かない。
     *
     * @param  string  $sku  糸品番
     * @param  string  $qtyKg  発注 kg
     * @return PurchaseOrder  明細と糸マスタを読み込んだ発注
     */
    private function makeYarnOrder(string $sku, string $qtyKg): PurchaseOrder
    {
        $material = Material::query()->create([
            'sku' => $sku,
            'type' => Material::TYPE_YARN,
            'name' => 'テスト糸',
            'unit' => 'kg',
        ]);
        $order = $this->makeOrder(PurchaseOrderType::YARN, PurchaseOrderStatus::ORDERED, [
            ['qty_tan' => '0.00'],
        ]);
        $order->lines[0]->update([
            'material_id' => $material->id,
            'qty_kg' => $qtyKg,
            'received_qty_kg' => 0,
            'qty_tan' => 0,
            'meters_per_tan' => null,
            'greige_id' => null,
        ]);

        return $order->fresh(['lines.material']);
    }

    /**
     * 仕様の製品発注を返す。入荷実績は置かないので、工程を手で選べる。
     *
     * @param  string  $sku  製品品番
     * @param  string  $qtyTan  発注反数
     * @return PurchaseOrder  明細と製品マスタを読み込んだ発注
     */
    private function makeProductOrder(string $sku, string $qtyTan): PurchaseOrder
    {
        $order = $this->makeOrder(PurchaseOrderType::PRODUCT, PurchaseOrderStatus::ORDERED, [
            ['qty_tan' => $qtyTan],
        ])->fresh(['lines.product']);
        $product = $order->lines[0]->product;
        $this->assertInstanceOf(Product::class, $product);
        $product->update(['sku' => $sku]);

        return $order->fresh(['lines.product']);
    }
}
