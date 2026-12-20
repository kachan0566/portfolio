<?php

namespace Tests\Feature\Purchase;

use App\Models\Master\Material;
use App\Models\Master\Product;
use App\Models\Purchase\PurchaseOrder;
use App\Support\Purchase\GreigeProductionProgress;
use App\Support\Purchase\PurchaseOrderStages;
use App\Support\Purchase\PurchaseOrderStatus;
use App\Support\Purchase\PurchaseOrderType;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * 糸・製品の詳細・一覧の工程が、生機用の進捗に置き換わらないことを確認する。
 *
 * R-06-01・R-06-02。生機の進捗表示は S4-02。製品一覧の一部入荷は既存テストで見る。
 */
class YarnProductPurchaseStageDisplayImpactTest extends TestCase
{
    use RefreshDatabase;
    use PreparesGreigeProductionStartOrders;

    /** 仕様の糸品番 */
    private const YARN_SKU = 'Y-R06-01';

    /** 仕様の製品品番 */
    private const PRODUCT_SKU = 'FAB-R06-01';

    /**
     * R-06-01: 糸・製品の詳細ヘッダーと一覧の工程マスが、今の工程名1つのままである。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_yarn_and_product_show_and_index_keep_stage_not_greige_progress(): void
    {
        $this->makeYarnAndProductWithStages();

        $yarnHtml = $this->get(route('purchases.show', $this->yarnOrderId()))
            ->assertOk()
            ->getContent();
        $this->assertShowKeepsSingleStage($yarnHtml, PurchaseOrderStages::YARN_ORDERED);

        $productHtml = $this->get(route('purchases.show', $this->productOrderId()))
            ->assertOk()
            ->getContent();
        $this->assertShowKeepsSingleStage($productHtml, PurchaseOrderStages::PRODUCT_DYEING);

        $indexHtml = $this->get(route('purchases.index'))->assertOk()->getContent();
        $this->assertSame(PurchaseOrderStages::YARN_ORDERED, $this->stageCellText($indexHtml, self::YARN_SKU));
        $this->assertSame(PurchaseOrderStages::PRODUCT_DYEING, $this->stageCellText($indexHtml, self::PRODUCT_SKU));
        $this->assertNull($this->progressCell($indexHtml, self::YARN_SKU));
        $this->assertNull($this->progressCell($indexHtml, self::PRODUCT_SKU));
        $this->assertSame(1, $this->stageBadgeCount($indexHtml, self::YARN_SKU));
        $this->assertSame(1, $this->stageBadgeCount($indexHtml, self::PRODUCT_SKU));
    }

    /**
     * R-06-02: 一覧検索は糸・製品の工程名で当たり、生機専用の進捗では残らない。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_index_search_matches_yarn_and_product_by_stage_not_greige_progress(): void
    {
        $this->makeYarnAndProductWithStages();

        $this->assertIndexSearchSkus(PurchaseOrderStages::YARN_ORDERED, [self::YARN_SKU]);
        $this->assertIndexSearchSkus(PurchaseOrderStages::PRODUCT_DYEING, [self::PRODUCT_SKU]);
        $this->assertIndexSearchSkus(GreigeProductionProgress::RECEIVING_NONE, []);
    }

    /**
     * 仕様の工程ありの糸・製品を置く。
     *
     * @return void 品番は定数どおり
     */
    private function makeYarnAndProductWithStages(): void
    {
        $this->makeYarnOrder(self::YARN_SKU, '100.000');
        $this->makeProductOrder(self::PRODUCT_SKU, '2.00');
    }

    /**
     * 詳細ヘッダーが従来の「工程」1つで、生機用の進捗枠が無いことを確認する。
     *
     * @param  string  $html  発注詳細の HTML
     * @param  string  $stage  今の工程名
     * @return void 合否は PHPUnit のアサーションで判定する
     */
    private function assertShowKeepsSingleStage(string $html, string $stage): void
    {
        $this->assertSame('工程', $this->kpiLabel($html, '工程'));
        $this->assertSame($stage, $this->kpiBadgeText($html, '工程'));
        $this->assertSame(1, $this->kpiBadgeCount($html, '工程'));
        $this->assertNull($this->elementById($html, 'greige-kpi-production-progress'));
        $this->assertNull($this->elementById($html, 'greige-kpi-receiving-progress'));
        $this->assertStringNotContainsString('生産進捗', $this->kpiBlock($html, '工程'));
        $this->assertStringNotContainsString('入荷進捗', $this->kpiBlock($html, '工程'));
    }

    /**
     * 工程／進捗で検索した一覧の品番が、期待と一致することを確認する。
     *
     * @param  string  $status  検索で選んだ言葉
     * @param  list<string>  $expectedSkus  残る品番。順不同
     * @return void 合否は PHPUnit のアサーションで判定する
     */
    private function assertIndexSearchSkus(string $status, array $expectedSkus): void
    {
        $html = $this->get(route('purchases.index', ['status' => $status]))
            ->assertOk()
            ->getContent();
        $this->assertEqualsCanonicalizing($expectedSkus, $this->indexSkus($html), $status);
    }

    /**
     * 一覧表の行の品番を返す。
     *
     * @param  string  $html  発注一覧の HTML
     * @return list<string>  data-sku
     */
    private function indexSkus(string $html): array
    {
        $xpath = $this->htmlXPath($html);
        $nodes = $xpath->query('//table[contains(@class,"data")]/tbody/tr[@data-sku]');
        $this->assertNotFalse($nodes);
        $skus = [];
        foreach ($nodes as $row) {
            if ($row instanceof DOMElement) {
                $skus[] = $row->getAttribute('data-sku');
            }
        }

        return $skus;
    }

    /**
     * 糸・製品行の工程マスの表示文字列を返す。
     *
     * @param  string  $html  発注一覧の HTML
     * @param  string  $sku  行を見分ける品番
     * @return string  工程バッジのテキスト
     */
    private function stageCellText(string $html, string $sku): string
    {
        return trim($this->stageCell($html, $sku)->textContent);
    }

    /**
     * 糸・製品行の工程マスのバッジ数を返す。
     *
     * @param  string  $html  発注一覧の HTML
     * @param  string  $sku  行を見分ける品番
     * @return int  span.badge の数
     */
    private function stageBadgeCount(string $html, string $sku): int
    {
        $count = 0;
        foreach ($this->stageCell($html, $sku)->getElementsByTagName('span') as $span) {
            if (str_contains($span->getAttribute('class'), 'badge')) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * 糸・製品行の工程マスを返す。
     *
     * @param  string  $html  発注一覧の HTML
     * @param  string  $sku  行を見分ける品番
     * @return DOMElement  工程列の td
     */
    private function stageCell(string $html, string $sku): DOMElement
    {
        $index = $this->stageColumnIndex($html);
        $xpath = $this->htmlXPath($html);
        $row = $xpath->query('//tr[@data-sku="'.$sku.'"]')->item(0);
        $this->assertInstanceOf(DOMElement::class, $row, '品番 '.$sku.' の行がない');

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
     * 生機行の進捗枠を返す。糸・製品なら null。
     *
     * @param  string  $html  発注一覧の HTML
     * @param  string  $sku  行を見分ける品番
     * @return DOMElement|null  greige-index-progress。無ければ null
     */
    private function progressCell(string $html, string $sku): ?DOMElement
    {
        $xpath = $this->htmlXPath($html);
        $node = $xpath->query('//tr[@data-sku="'.$sku.'"]//*[contains(@class,"greige-index-progress")]')->item(0);

        return $node instanceof DOMElement ? $node : null;
    }

    /**
     * 「工程」列の位置（0始まり）を返す。
     *
     * @param  string  $html  発注一覧の HTML
     * @return int  列番号
     */
    private function stageColumnIndex(string $html): int
    {
        $xpath = $this->htmlXPath($html);
        $headers = $xpath->query('//table[contains(@class,"data")]/thead/tr/th');
        $this->assertNotFalse($headers);
        $index = 0;
        foreach ($headers as $th) {
            if (trim($th->textContent) === '工程') {
                return $index;
            }
            $index++;
        }
        $this->fail('工程列がない');
    }

    /**
     * 指定ラベルの KPI のラベル文字列を返す。
     *
     * @param  string  $html  発注詳細の HTML
     * @param  string  $label  kpi__label の文言
     * @return string  ラベル
     */
    private function kpiLabel(string $html, string $label): string
    {
        $block = $this->kpiElement($html, $label);
        $xpath = new DOMXPath($block->ownerDocument);
        $node = $xpath->query('.//div[contains(@class,"kpi__label")]', $block)->item(0);
        $this->assertInstanceOf(DOMElement::class, $node);

        return trim($node->textContent);
    }

    /**
     * 指定ラベルの KPI のバッジ文言を返す。
     *
     * @param  string  $html  発注詳細の HTML
     * @param  string  $label  kpi__label の文言
     * @return string  バッジのテキスト
     */
    private function kpiBadgeText(string $html, string $label): string
    {
        $block = $this->kpiElement($html, $label);
        $xpath = new DOMXPath($block->ownerDocument);
        $node = $xpath->query('.//span[contains(@class,"badge")]', $block)->item(0);
        $this->assertInstanceOf(DOMElement::class, $node, $label.' のバッジがない');

        return trim($node->textContent);
    }

    /**
     * 指定ラベルの KPI のバッジ数を返す。
     *
     * @param  string  $html  発注詳細の HTML
     * @param  string  $label  kpi__label の文言
     * @return int  span.badge の数
     */
    private function kpiBadgeCount(string $html, string $label): int
    {
        $block = $this->kpiElement($html, $label);
        $xpath = new DOMXPath($block->ownerDocument);
        $nodes = $xpath->query('.//span[contains(@class,"badge")]', $block);
        $this->assertNotFalse($nodes);

        return $nodes->length;
    }

    /**
     * 指定ラベルの KPI ブロックの HTML を返す。
     *
     * @param  string  $html  発注詳細の HTML
     * @param  string  $label  kpi__label の文言
     * @return string  その KPI の内側
     */
    private function kpiBlock(string $html, string $label): string
    {
        $block = $this->kpiElement($html, $label);

        return $block->ownerDocument?->saveHTML($block) ?? '';
    }

    /**
     * 指定ラベルの KPI 要素を返す。
     *
     * @param  string  $html  発注詳細の HTML
     * @param  string  $label  kpi__label の文言
     * @return DOMElement  その KPI
     */
    private function kpiElement(string $html, string $label): DOMElement
    {
        $xpath = $this->htmlXPath($html);
        $node = $xpath->query(
            '//div[contains(concat(" ", normalize-space(@class), " "), " kpi ")]'
            .'[.//div[contains(@class,"kpi__label") and normalize-space()="'.$label.'"]]'
        )->item(0);
        $this->assertInstanceOf(DOMElement::class, $node, $label.' の枠がない');

        return $node;
    }

    /**
     * id 付き要素を返す。無ければ null。
     *
     * @param  string  $html  画面の HTML
     * @param  string  $id  要素の id
     * @return DOMElement|null  その要素
     */
    private function elementById(string $html, string $id): ?DOMElement
    {
        $xpath = $this->htmlXPath($html);
        $node = $xpath->query('//*[@id="'.$id.'"]')->item(0);

        return $node instanceof DOMElement ? $node : null;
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
     * 仕様の製品発注を返す。入荷実績は置かない。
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

    /**
     * 置いた糸発注の ID を返す。
     *
     * @return int  purchases.id
     */
    private function yarnOrderId(): int
    {
        $id = PurchaseOrder::query()
            ->where('type', PurchaseOrderType::YARN)
            ->value('id');
        $this->assertNotNull($id);

        return (int) $id;
    }

    /**
     * 置いた製品発注の ID を返す。
     *
     * @return int  purchases.id
     */
    private function productOrderId(): int
    {
        $id = PurchaseOrder::query()
            ->where('type', PurchaseOrderType::PRODUCT)
            ->value('id');
        $this->assertNotNull($id);

        return (int) $id;
    }
}
