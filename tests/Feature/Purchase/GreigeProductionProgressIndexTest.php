<?php

namespace Tests\Feature\Purchase;

use App\Models\Purchase\GreigeProductionStartLine;
use App\Models\Purchase\PurchaseOrder;
use App\Models\Purchase\PurchaseOrderLine;
use App\Models\Receiving\ReceivingLine;
use App\Models\Yarn\YarnAllocation;
use App\Models\Yarn\YarnStockMovement;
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
 * 発注一覧の生機行が、決まり役 forOrder の進捗を工程マスに並べ、発注単位で検索できることを確認する。
 *
 * 列は増やさない。開く・検索だけでは保存しない。
 */
class GreigeProductionProgressIndexTest extends TestCase
{
    use RefreshDatabase;
    use PreparesGreigeProductionStartOrders;

    /**
     * S4-02-02 の表示側: 一覧は発注1行。工程マスの進捗は発注全体。列は増えない。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_index_shows_line_progress_in_the_stage_cell_without_adding_a_column(): void
    {
        $mixed = $this->makeMixedAb();
        $orderC = $this->makeOrderC();
        $skuA = (string) $mixed->lines[0]->greige?->sku;
        $skuB = (string) $mixed->lines[1]->greige?->sku;
        $skuC = (string) $orderC->lines[0]->greige?->sku;
        $before = $this->persistenceSnapshot();

        $html = $this->get(route('purchases.index'))->assertOk()->getContent();

        $this->assertSame(11, $this->indexColumnCount($html));
        $this->assertSame(1, $this->indexRowCount($html, $skuA));
        $this->assertSame($this->indexRowHtml($html, $skuA), $this->indexRowHtml($html, $skuB));
        $this->assertProgressCell($html, $skuA, '一部生産中', '一部入荷');
        $this->assertProgressCell($html, $skuB, '一部生産中', '一部入荷');
        $this->assertProgressCell($html, $skuC, '一部生産中', '未入荷');
        $this->assertSame($before, $this->persistenceSnapshot());
    }

    /**
     * S4-02-03 の一覧側: 発注全体が全量入荷のときだけ生産進捗を出さない。織編機投入済は出さない。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_index_hides_production_progress_only_where_fully_received(): void
    {
        $mixed = $this->makeFullyReceivedMixed();
        $legacy = $this->makeLegacyFullyReceived();
        $skuA = (string) $mixed->lines[0]->greige?->sku;
        $skuB = (string) $mixed->lines[1]->greige?->sku;
        $skuLegacy = (string) $legacy->lines[0]->greige?->sku;
        $before = $this->persistenceSnapshot();

        $html = $this->get(route('purchases.index'))->assertOk()->getContent();

        $this->assertProgressCell($html, $skuA, '一部生産中', '一部入荷');
        $this->assertProgressCell($html, $skuB, '一部生産中', '一部入荷');
        $this->assertProgressCell($html, $skuLegacy, '', '入荷済み');
        $this->assertStringNotContainsString('織編機投入済', $this->progressCellText($html, $skuLegacy));
        $this->assertSame($before, $this->persistenceSnapshot());
    }

    /**
     * 糸・製品の工程マスは今の工程のままである。生機の2つの進捗にはしない。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_index_keeps_yarn_and_product_stage_as_a_single_badge(): void
    {
        $yarn = $this->makeYarnRemaining100Kg();
        $product = $this->makeOrder(PurchaseOrderType::PRODUCT, PurchaseOrderStatus::ORDERED, [
            ['qty_tan' => '2.00'],
        ])->fresh(['lines.product']);
        $yarnSku = (string) $yarn->lines[0]->material?->sku;
        $productSku = (string) $product->lines[0]->product?->sku;

        $html = $this->get(route('purchases.index'))->assertOk()->getContent();

        $this->assertSame(PurchaseOrderStages::YARN_ORDERED, $this->stageCellText($html, $yarnSku));
        $this->assertSame(PurchaseOrderStages::PRODUCT_DYEING, $this->stageCellText($html, $productSku));
        $this->assertNull($this->progressCell($html, $yarnSku));
        $this->assertNull($this->progressCell($html, $productSku));
    }

    /**
     * S4-02-02 の検索側: 明細ではなく発注全体の進捗で残す。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_index_search_keeps_lines_by_line_progress_not_order_totals(): void
    {
        $mixed = $this->makeMixedAb();
        $orderC = $this->makeOrderC();
        $skuA = (string) $mixed->lines[0]->greige?->sku;
        $skuB = (string) $mixed->lines[1]->greige?->sku;
        $skuC = (string) $orderC->lines[0]->greige?->sku;
        $before = $this->persistenceSnapshot();

        $this->assertIndexSearchHasSkus(GreigeProductionProgress::PRODUCTION_IN_PROGRESS, []);
        $this->assertIndexSearchHasSkus(GreigeProductionProgress::RECEIVING_PARTIAL, [$skuA, $skuB]);
        $this->assertIndexSearchHasSkus(GreigeProductionProgress::RECEIVING_NONE, [$skuC]);
        $this->assertIndexSearchHasSkus(GreigeProductionProgress::PRODUCTION_PARTIAL, [$skuA, $skuB, $skuC]);
        $this->assertSame($before, $this->persistenceSnapshot());
    }

    /**
     * S4-02-03 の検索側: 全量入荷は入荷済みで見つかり、生産中・発注済では見つからない。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_index_search_finds_fully_received_by_received_not_production(): void
    {
        $mixed = $this->makeFullyReceivedMixed();
        $legacy = $this->makeLegacyFullyReceived();
        $skuA = (string) $mixed->lines[0]->greige?->sku;
        $skuB = (string) $mixed->lines[1]->greige?->sku;
        $skuLegacy = (string) $legacy->lines[0]->greige?->sku;
        $before = $this->persistenceSnapshot();

        $this->assertFalse($this->indexSearchContainsSku(GreigeProductionProgress::RECEIVING_DONE, $skuA));
        $this->assertFalse($this->indexSearchContainsSku(GreigeProductionProgress::RECEIVING_DONE, $skuB));
        $this->assertTrue($this->indexSearchContainsSku(GreigeProductionProgress::RECEIVING_DONE, $skuLegacy));

        $this->assertFalse($this->indexSearchContainsSku(GreigeProductionProgress::PRODUCTION_IN_PROGRESS, $skuA));
        $this->assertFalse($this->indexSearchContainsSku(GreigeProductionProgress::PRODUCTION_IN_PROGRESS, $skuB));
        $this->assertFalse($this->indexSearchContainsSku(GreigeProductionProgress::PRODUCTION_IN_PROGRESS, $skuLegacy));

        $this->assertFalse($this->indexSearchContainsSku(GreigeProductionProgress::PRODUCTION_ORDERED, $skuA));
        $this->assertFalse($this->indexSearchContainsSku(GreigeProductionProgress::PRODUCTION_ORDERED, $skuB));
        $this->assertFalse($this->indexSearchContainsSku(GreigeProductionProgress::PRODUCTION_ORDERED, $skuLegacy));
        $this->assertTrue($this->indexSearchContainsSku(GreigeProductionProgress::PRODUCTION_PARTIAL, $skuA));
        $this->assertTrue($this->indexSearchContainsSku(GreigeProductionProgress::RECEIVING_PARTIAL, $skuB));
        $this->assertSame($before, $this->persistenceSnapshot());
    }

    /**
     * S4-02-04: 候補と、下書き・キャンセルの優先を確認する。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_index_search_options_prefer_draft_and_cancelled_over_progress(): void
    {
        $formal = $this->makeOrder(PurchaseOrderType::GREIGE, PurchaseOrderStatus::ORDERED, [
            ['qty_tan' => '10.00'],
        ]);
        $draft = $this->makeGreigeOrder(['status' => PurchaseOrderStatus::DRAFT]);
        $cancelled = $this->makeGreigeOrder(['status' => PurchaseOrderStatus::CANCELLED]);
        $yarn = $this->makeYarnRemaining100Kg();
        $product = $this->makeOrder(PurchaseOrderType::PRODUCT, PurchaseOrderStatus::ORDERED, [
            ['qty_tan' => '2.00'],
        ])->fresh(['lines.product']);
        $formalSku = (string) $formal->lines[0]->greige?->sku;
        $draftSku = (string) $draft->lines[0]->greige?->sku;
        $cancelledSku = (string) $cancelled->lines[0]->greige?->sku;
        $yarnSku = (string) $yarn->lines[0]->material?->sku;
        $productSku = (string) $product->lines[0]->product?->sku;
        $before = $this->persistenceSnapshot();

        $html = $this->get(route('purchases.index'))->assertOk()->getContent();
        $this->assertStringContainsString('工程／進捗', $html);
        $options = $this->statusOptionValues($html);
        $this->assertContains(PurchaseOrderStages::LABEL_DRAFT, $options);
        $this->assertContains(PurchaseOrderStages::LABEL_CANCELLED, $options);
        $this->assertContains(GreigeProductionProgress::PRODUCTION_ORDERED, $options);
        $this->assertContains(GreigeProductionProgress::PRODUCTION_PARTIAL, $options);
        $this->assertContains(GreigeProductionProgress::PRODUCTION_IN_PROGRESS, $options);
        $this->assertContains(GreigeProductionProgress::RECEIVING_NONE, $options);
        $this->assertContains(GreigeProductionProgress::RECEIVING_PARTIAL, $options);
        $this->assertContains(GreigeProductionProgress::RECEIVING_DONE, $options);
        $this->assertNotContains(PurchaseOrderStages::GREIGE_WEAVING, $options);

        $this->assertIndexSearchSkus(PurchaseOrderStages::LABEL_DRAFT, [$draftSku]);
        $this->assertIndexSearchSkus(PurchaseOrderStages::LABEL_CANCELLED, [$cancelledSku]);
        $this->assertIndexSearchSkus(GreigeProductionProgress::PRODUCTION_ORDERED, [$formalSku]);
        $this->assertIndexSearchSkus(GreigeProductionProgress::RECEIVING_NONE, [$formalSku]);
        foreach ([
            GreigeProductionProgress::PRODUCTION_ORDERED,
            GreigeProductionProgress::RECEIVING_NONE,
        ] as $status) {
            $skus = $this->indexSearchSkus($status);
            $this->assertNotContains($draftSku, $skus);
            $this->assertNotContains($cancelledSku, $skus);
            $this->assertNotContains($yarnSku, $skus);
            $this->assertNotContains($productSku, $skus);
        }
        $this->assertSame($before, $this->persistenceSnapshot());
    }

    /**
     * 仕様の混在ABを作る。
     *
     * @return PurchaseOrder  明細順は A, B。品番は別
     */
    private function makeMixedAb(): PurchaseOrder
    {
        $order = $this->makeOrder(PurchaseOrderType::GREIGE, PurchaseOrderStatus::ORDERED, [
            ['qty_tan' => '4.00', 'received_qty_tan' => '1.00'],
            ['qty_tan' => '6.00'],
        ]);
        $this->addStartQty($order, $order->lines[0], '4.00', self::REQUEST_ID_P);
        $this->addReceivingQty($order->lines[0], '1.00');

        return $order->fresh(['lines.greige']);
    }

    /**
     * 仕様の C の別発注を作る。
     *
     * @return PurchaseOrder  明細1件
     */
    private function makeOrderC(): PurchaseOrder
    {
        $order = $this->makeOrder(PurchaseOrderType::GREIGE, PurchaseOrderStatus::ORDERED, [
            ['qty_tan' => '10.00'],
        ]);
        $this->addStartQty($order, $order->lines[0], '4.00', self::REQUEST_ID_Q);

        return $order->fresh(['lines.greige']);
    }

    /**
     * 全量入荷の混在（Aだけ全量入荷、Bは未開始）を作る。
     *
     * @return PurchaseOrder  明細順は A, B
     */
    private function makeFullyReceivedMixed(): PurchaseOrder
    {
        $order = $this->makeOrder(PurchaseOrderType::GREIGE, PurchaseOrderStatus::ORDERED, [
            ['qty_tan' => '4.00', 'received_qty_tan' => '4.00'],
            ['qty_tan' => '6.00'],
        ]);
        $this->addStartQty($order, $order->lines[0], '4.00', self::REQUEST_ID_P);
        $this->addReceivingQty($order->lines[0], '4.00');

        return $order->fresh(['lines.greige']);
    }

    /**
     * 開始なしの旧全量入荷を作る。手動工程に織編機投入済を残す。
     *
     * @return PurchaseOrder  明細1件
     */
    private function makeLegacyFullyReceived(): PurchaseOrder
    {
        $order = $this->makeOrder(PurchaseOrderType::GREIGE, PurchaseOrderStatus::RECEIVED, [
            ['qty_tan' => '10.00', 'received_qty_tan' => '10.00'],
        ]);
        $order->lines[0]->update(['stage' => PurchaseOrderStages::GREIGE_WEAVING]);
        $this->addReceivingQty($order->lines[0], '10.00');

        return $order->fresh(['lines.greige']);
    }

    /**
     * 工程マスの進捗が、詳細と同じ言葉であることを確認する。
     *
     * @param  string  $html  発注一覧の HTML
     * @param  string  $sku  行を見分ける品番
     * @param  string  $production  生産進捗。出さないときは空文字
     * @param  string  $receiving  入荷進捗
     * @return void 合否は PHPUnit のアサーションで判定する
     */
    private function assertProgressCell(string $html, string $sku, string $production, string $receiving): void
    {
        $cell = $this->progressCell($html, $sku);
        $this->assertInstanceOf(DOMElement::class, $cell, '品番 '.$sku.' の進捗マスがない');

        $badges = [];
        foreach ($cell->getElementsByTagName('span') as $span) {
            $badges[] = trim($span->textContent);
        }
        $expected = $production === '' ? [$receiving] : [$production, $receiving];
        $this->assertSame($expected, $badges, $sku.' の工程マス');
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
        $this->assertEqualsCanonicalizing($expectedSkus, $this->indexSearchLineSkus($status), $status);
    }

    /**
     * 工程／進捗で検索した一覧に、指定品番が過不足なく残ることを確認する。
     *
     * @param  string  $status  検索で選んだ言葉
     * @param  list<string>  $expectedSkus  残る品番。順不同。同じ発注の複数品番も含む
     * @return void 合否は PHPUnit のアサーションで判定する
     */
    private function assertIndexSearchHasSkus(string $status, array $expectedSkus): void
    {
        $this->assertEqualsCanonicalizing($expectedSkus, $this->indexSearchLineSkus($status), $status);
    }

    /**
     * 工程／進捗で検索した一覧に、指定品番の行があるかを返す。
     *
     * @param  string  $status  検索で選んだ言葉
     * @param  string  $sku  残っていてほしい品番
     * @return bool  残っているとき true
     */
    private function indexSearchContainsSku(string $status, string $sku): bool
    {
        return in_array($sku, $this->indexSearchLineSkus($status), true);
    }

    /**
     * 工程／進捗で検索した一覧の品番を、行の data-sku からバラして返す。
     *
     * @param  string  $status  検索で選んだ言葉
     * @return list<string>  カンマ区切りを分解した品番
     */
    private function indexSearchLineSkus(string $status): array
    {
        $skus = [];
        foreach ($this->indexSearchSkus($status) as $dataSku) {
            foreach (preg_split('/,\s*/', $dataSku) ?: [] as $part) {
                if ($part !== '') {
                    $skus[] = $part;
                }
            }
        }

        return $skus;
    }

    /**
     * 工程／進捗で検索した一覧の品番を返す。
     *
     * @param  string  $status  検索で選んだ言葉
     * @return list<string>  残った行の data-sku
     */
    private function indexSearchSkus(string $status): array
    {
        $html = $this->get(route('purchases.index', ['status' => $status]))
            ->assertOk()
            ->getContent();

        return $this->indexSkus($html);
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
     * 検索欄の工程／進捗の候補値を返す。「すべて」は除く。
     *
     * @param  string  $html  発注一覧の HTML
     * @return list<string>  option の value
     */
    private function statusOptionValues(string $html): array
    {
        $xpath = $this->htmlXPath($html);
        $nodes = $xpath->query('//select[@id="search-status"]/option');
        $this->assertNotFalse($nodes);
        $values = [];
        foreach ($nodes as $option) {
            if (! $option instanceof DOMElement) {
                continue;
            }
            $value = $option->getAttribute('value');
            if ($value !== '') {
                $values[] = $value;
            }
        }

        return $values;
    }

    /**
     * 生機行の工程マス（進捗を並べる枠）の表示文字列を返す。
     *
     * @param  string  $html  発注一覧の HTML
     * @param  string  $sku  行を見分ける品番
     * @return string  工程マスのテキスト
     */
    private function progressCellText(string $html, string $sku): string
    {
        $cell = $this->progressCell($html, $sku);
        $this->assertInstanceOf(DOMElement::class, $cell, '品番 '.$sku.' の進捗マスがない');

        return trim($cell->textContent);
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
        $node = $xpath->query($this->skuRowXPath($sku).'//*[contains(@class,"greige-index-progress")]')->item(0);

        return $node instanceof DOMElement ? $node : null;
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
        $index = $this->stageColumnIndex($html);
        $xpath = $this->htmlXPath($html);
        $row = $xpath->query($this->skuRowXPath($sku))->item(0);
        $this->assertInstanceOf(DOMElement::class, $row, '品番 '.$sku.' の行がない');

        $cells = [];
        foreach ($row->childNodes as $child) {
            if ($child instanceof DOMElement && $child->tagName === 'td') {
                $cells[] = $child;
            }
        }
        $this->assertArrayHasKey($index, $cells);

        return trim($cells[$index]->textContent);
    }

    /**
     * 指定品番を含む一覧行の数を返す。
     *
     * @param  string  $html  発注一覧の HTML
     * @param  string  $sku  行を見分ける品番
     * @return int  一致した tr の数
     */
    private function indexRowCount(string $html, string $sku): int
    {
        $nodes = $this->htmlXPath($html)->query($this->skuRowXPath($sku));
        $this->assertNotFalse($nodes);

        return $nodes->length;
    }

    /**
     * 指定品番を含む一覧行の HTML を返す。
     *
     * @param  string  $html  発注一覧の HTML
     * @param  string  $sku  行を見分ける品番
     * @return string  その行の HTML
     */
    private function indexRowHtml(string $html, string $sku): string
    {
        $row = $this->htmlXPath($html)->query($this->skuRowXPath($sku))->item(0);
        $this->assertInstanceOf(DOMElement::class, $row, '品番 '.$sku.' の行がない');

        return $row->ownerDocument?->saveHTML($row) ?? '';
    }

    /**
     * カンマ区切りの data-sku から、指定品番の行を探す XPath を返す。
     *
     * @param  string  $sku  行を見分ける品番
     * @return string  tr を指す XPath
     */
    private function skuRowXPath(string $sku): string
    {
        return '//tr[contains(concat(\', \', @data-sku, \', \'), concat(\', \', \''.$sku.'\', \', \'))]';
    }

    /**
     * 一覧表の列数を返す。工程列を分けていないことを見る。
     *
     * @param  string  $html  発注一覧の HTML
     * @return int  thead の th の数
     */
    private function indexColumnCount(string $html): int
    {
        $xpath = $this->htmlXPath($html);
        $headers = $xpath->query('//table[contains(@class,"data")]/thead/tr/th');
        $this->assertNotFalse($headers);
        $this->assertGreaterThan(0, $headers->length);

        return $headers->length;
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
     * 発注・明細控え・開始実績・入荷明細・糸の増減・引当を控える。
     *
     * @return array<string, mixed> 開く前後の比較用
     */
    private function persistenceSnapshot(): array
    {
        return [
            'orders' => PurchaseOrder::query()
                ->orderBy('id')
                ->get(['id', 'status', 'type'])
                ->toArray(),
            'lines' => PurchaseOrderLine::query()
                ->orderBy('id')
                ->get(['id', 'qty_tan', 'received_qty_tan', 'stage'])
                ->toArray(),
            'starts' => GreigeProductionStartLine::query()
                ->orderBy('id')
                ->get(['id', 'purchase_order_line_id', 'qty_tan'])
                ->toArray(),
            'receiving_lines' => ReceivingLine::query()
                ->orderBy('id')
                ->get(['id', 'purchase_order_line_id', 'qty_tan'])
                ->toArray(),
            'movements' => YarnStockMovement::query()
                ->orderBy('id')
                ->get(['id', 'material_id', 'qty_kg'])
                ->toArray(),
            'allocations' => YarnAllocation::query()
                ->orderBy('id')
                ->get(['id', 'purchase_order_id', 'material_id', 'qty_kg'])
                ->toArray(),
        ];
    }
}
