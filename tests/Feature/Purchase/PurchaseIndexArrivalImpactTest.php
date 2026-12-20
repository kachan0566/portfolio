<?php

namespace Tests\Feature\Purchase;

use App\Models\Master\Material;
use App\Models\Master\Product;
use App\Models\Purchase\PurchaseOrder;
use App\Support\Purchase\PurchaseOrderStatus;
use App\Support\Purchase\PurchaseOrderType;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * 糸・製品の一覧行に、入荷予定日とメモの入力が残ることを確認する。
 *
 * R-12-01。開始後の生機の一覧更新は S5-01-02。保存は既存テストで見る。
 */
class PurchaseIndexArrivalImpactTest extends TestCase
{
    use RefreshDatabase;
    use PreparesGreigeProductionStartOrders;

    /**
     * R-12-01: 糸・製品の一覧行に、入荷予定日とメモの入力が残る。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_yarn_and_product_index_rows_keep_arrival_inputs(): void
    {
        $this->makeYarnOrder('Y-R12-01', '100.000');
        $this->makeProductOrder('FAB-R12-01', '2.00');

        $html = $this->get(route('purchases.index'))->assertOk()->getContent();

        $this->assertIndexRowHasArrivalInputs($html, 'Y-R12-01');
        $this->assertIndexRowHasArrivalInputs($html, 'FAB-R12-01');
    }

    /**
     * 指定品番の一覧行に、入荷予定日とメモの入力があることを確認する。
     *
     * @param  string  $html  発注一覧の HTML
     * @param  string  $sku  行を見分ける品番
     * @return void  無ければ失敗させる
     */
    private function assertIndexRowHasArrivalInputs(string $html, string $sku): void
    {
        $row = $this->indexRow($html, $sku);
        $inner = $row->ownerDocument?->saveHTML($row) ?? '';
        $this->assertStringContainsString('name="expected_arrival_date"', $inner, $sku.' に入荷予定日が無い');
        $this->assertStringContainsString('name="arrival_memo"', $inner, $sku.' にメモが無い');
    }

    /**
     * 一覧の指定品番の行を返す。
     *
     * @param  string  $html  発注一覧の HTML
     * @param  string  $sku  data-sku
     * @return DOMElement  その行
     */
    private function indexRow(string $html, string $sku): DOMElement
    {
        $document = new DOMDocument();
        $loaded = $document->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NOERROR);
        $this->assertTrue($loaded);
        $xpath = new DOMXPath($document);
        $nodes = $xpath->query('//table[contains(@class,"data")]/tbody/tr[@data-sku="'.$sku.'"]');
        $this->assertNotFalse($nodes);
        $row = $nodes->item(0);
        $this->assertInstanceOf(DOMElement::class, $row, '品番 '.$sku.' の行がない');

        return $row;
    }

    /**
     * 仕様の糸発注を返す。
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
     * 仕様の製品発注を返す。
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
