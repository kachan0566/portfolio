<?php

namespace Tests\Feature\Order;

use App\Models\Master\Customer;
use App\Models\Master\Greige;
use App\Models\Master\Material;
use App\Models\Master\Product;
use App\Models\Order\Order;
use App\Models\Recipe\GreigeRecipe;
use App\Models\Recipe\GreigeRecipeLine;
use App\Support\Purchase\GreigeProductionProgress;
use App\Support\Purchase\PurchaseOrderStages;
use App\Support\Purchase\PurchaseOrderStatus;
use App\Support\Purchase\PurchaseOrderType;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Purchase\PreparesGreigeProductionStartOrders;
use Tests\TestCase;

/**
 * 受注詳細の生産状況が、発注画面用の進捗に置き換わらないことを確認する。
 *
 * R-07-01。発注詳細・一覧の生機進捗は S4-02。糸・製品の発注画面は R-06-01。
 */
class OrderProductionStatusImpactTest extends TestCase
{
    use RefreshDatabase;
    use PreparesGreigeProductionStartOrders;

    /** 仕様の糸品番 */
    private const YARN_SKU = 'Y-R07-01';

    /** 仕様の生機品番 */
    private const GREIGE_SKU = 'G-R07-01';

    /** 仕様の製品品番 */
    private const PRODUCT_SKU = 'FAB-R07-01';

    /**
     * R-07-01: 生産状況の工程列は、糸・生機・製品とも今の工程名1つである。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_order_show_production_status_keeps_traditional_stage_not_greige_progress(): void
    {
        $salesOrder = $this->makeThreeTypeOrder();

        $html = $this->get(route('orders.show', $salesOrder->id))
            ->assertOk()
            ->getContent();

        $this->assertProductionStage($html, self::YARN_SKU, PurchaseOrderStages::YARN_ORDERED);
        $this->assertProductionStage(
            $html,
            self::GREIGE_SKU,
            PurchaseOrderStages::GREIGE_SHIPPED.PurchaseOrderStages::PARTIAL_SUFFIX,
        );
        $this->assertProductionStage($html, self::PRODUCT_SKU, PurchaseOrderStages::PRODUCT_DYEING);
        $this->assertCount(3, $this->productionRows($html));
    }

    /**
     * 仕様の「3種が並ぶ受注」を返す。
     *
     * @return Order  製品 FAB-R07-01 を指す受注
     */
    private function makeThreeTypeOrder(): Order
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
            'meters_per_tan' => 100,
        ]);
        $this->attachRecipe($greige, $yarn);

        $product = Product::query()->create([
            'greige_id' => $greige->id,
            'sku' => self::PRODUCT_SKU,
            'name' => 'テスト製品',
            'color' => 'ホワイト',
            'price' => 1000,
            'category' => '生地',
            'unit' => '反',
            'meters_per_tan' => 50,
        ]);
        $customer = Customer::query()->create([
            'name' => 'テスト得意先',
        ]);
        $salesOrder = Order::query()->create([
            'code' => 'SO-R07-01',
            'customer_id' => $customer->id,
            'product_id' => $product->id,
            'order_qty_mode' => 'tan',
            'qty_tan' => 2,
            'qty_meters' => 100,
            'order_date' => '2026-12-01',
            'due_date' => '2026-12-20',
        ]);

        $yarnOrder = $this->makeOrder(PurchaseOrderType::YARN, PurchaseOrderStatus::ORDERED, [
            ['qty_tan' => '0.00'],
        ]);
        $yarnOrder->lines[0]->update([
            'material_id' => $yarn->id,
            'qty_kg' => '100.000',
            'received_qty_kg' => 0,
            'qty_tan' => 0,
            'meters_per_tan' => null,
            'greige_id' => null,
        ]);

        $greigeOrder = $this->makeOrder(PurchaseOrderType::GREIGE, PurchaseOrderStatus::ORDERED, [
            ['qty_tan' => '10.00', 'received_qty_tan' => '2.00'],
        ]);
        $greigeLine = $greigeOrder->lines[0];
        $greigeLine->update([
            'greige_id' => $greige->id,
            'received_qty_m' => '2.00',
        ]);
        $this->addStartQty($greigeOrder, $greigeLine, '4.00', self::REQUEST_ID_P);
        $this->addReceivingQty($greigeLine, '2.00');

        $productOrder = $this->makeOrder(PurchaseOrderType::PRODUCT, PurchaseOrderStatus::ORDERED, [
            ['qty_tan' => '2.00'],
        ]);
        $productOrder->update(['order_id' => $salesOrder->id]);
        $productOrder->lines[0]->update(['product_id' => $product->id]);

        return $salesOrder;
    }

    /**
     * 生機に糸1種類のレシピを付ける。
     *
     * @param  Greige  $greige  対象生機
     * @param  Material  $yarn  レシピの糸
     * @return void 行の追加だけ行う
     */
    private function attachRecipe(Greige $greige, Material $yarn): void
    {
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
    }

    /**
     * 生産状況の指定品番行が、今の工程名1つであることを確認する。
     *
     * @param  string  $html  受注詳細の HTML
     * @param  string  $sku  行を見分ける品番
     * @param  string  $stage  今の工程名
     * @return void 合否は PHPUnit のアサーションで判定する
     */
    private function assertProductionStage(string $html, string $sku, string $stage): void
    {
        $cell = $this->productionStageCell($html, $sku);
        $this->assertSame($stage, trim($cell->textContent), $sku.' の工程');
        $this->assertSame(1, $this->badgeCount($cell), $sku.' の工程バッジ数');
        $inner = $cell->ownerDocument?->saveHTML($cell) ?? '';
        $this->assertStringNotContainsString(GreigeProductionProgress::PRODUCTION_PARTIAL, $inner);
        $this->assertStringNotContainsString(GreigeProductionProgress::PRODUCTION_ORDERED.'／'.GreigeProductionProgress::RECEIVING_NONE, $inner);
        $this->assertStringNotContainsString('>'.GreigeProductionProgress::PRODUCTION_ORDERED.'<', $inner);
        $this->assertStringNotContainsString('>'.GreigeProductionProgress::RECEIVING_NONE.'<', $inner);
        $this->assertStringNotContainsString('>'.GreigeProductionProgress::RECEIVING_PARTIAL.'<', $inner);
    }

    /**
     * 生産状況の指定品番行の工程セルを返す。
     *
     * @param  string  $html  受注詳細の HTML
     * @param  string  $sku  行を見分ける品番
     * @return DOMElement  工程列
     */
    private function productionStageCell(string $html, string $sku): DOMElement
    {
        $index = $this->productionColumnIndex($html, '工程');
        $row = $this->productionRow($html, $sku);

        $cells = [];
        foreach ($row->childNodes as $child) {
            if ($child instanceof DOMElement && $child->tagName === 'td') {
                $cells[] = $child;
            }
        }
        $this->assertArrayHasKey($index, $cells);

        return $cells[$index];
    }

    /**
     * 生産状況の指定品番の行を返す。
     *
     * @param  string  $html  受注詳細の HTML
     * @param  string  $sku  品番
     * @return DOMElement  その行
     */
    private function productionRow(string $html, string $sku): DOMElement
    {
        foreach ($this->productionRows($html) as $row) {
            $skuIndex = $this->productionColumnIndex($html, '品番');
            $cells = [];
            foreach ($row->childNodes as $child) {
                if ($child instanceof DOMElement && $child->tagName === 'td') {
                    $cells[] = $child;
                }
            }
            if (isset($cells[$skuIndex]) && trim($cells[$skuIndex]->textContent) === $sku) {
                return $row;
            }
        }
        $this->fail('生産状況に品番 '.$sku.' の行がない');
    }

    /**
     * 生産状況表の行を返す。
     *
     * @param  string  $html  受注詳細の HTML
     * @return list<DOMElement>  tbody の tr
     */
    private function productionRows(string $html): array
    {
        $xpath = $this->htmlXPath($html);
        $nodes = $xpath->query(
            '//h3[contains(normalize-space(.), "生産状況")]/following-sibling::div[contains(@class,"table-wrap")][1]//tbody/tr'
        );
        $this->assertNotFalse($nodes);
        $rows = [];
        foreach ($nodes as $row) {
            if ($row instanceof DOMElement) {
                $rows[] = $row;
            }
        }

        return $rows;
    }

    /**
     * 生産状況表の列位置（0始まり）を返す。
     *
     * @param  string  $html  受注詳細の HTML
     * @param  string  $header  列見出し
     * @return int  列番号
     */
    private function productionColumnIndex(string $html, string $header): int
    {
        $xpath = $this->htmlXPath($html);
        $headers = $xpath->query(
            '//h3[contains(normalize-space(.), "生産状況")]/following-sibling::div[contains(@class,"table-wrap")][1]//thead/tr/th'
        );
        $this->assertNotFalse($headers);
        $index = 0;
        foreach ($headers as $th) {
            if (trim($th->textContent) === $header) {
                return $index;
            }
            $index++;
        }
        $this->fail('生産状況に列 '.$header.' がない');
    }

    /**
     * セル内のバッジ数を返す。
     *
     * @param  DOMElement  $cell  工程セル
     * @return int  span.badge の数
     */
    private function badgeCount(DOMElement $cell): int
    {
        $count = 0;
        foreach ($cell->getElementsByTagName('span') as $span) {
            if (str_contains($span->getAttribute('class'), 'badge')) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * HTML から XPath を作る。
     *
     * @param  string  $html  画面全体の HTML
     * @return DOMXPath  検索用
     */
    private function htmlXPath(string $html): DOMXPath
    {
        $document = new DOMDocument();
        $loaded = $document->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NOERROR);
        $this->assertTrue($loaded);

        return new DOMXPath($document);
    }
}
