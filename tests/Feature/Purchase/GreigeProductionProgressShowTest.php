<?php

namespace Tests\Feature\Purchase;

use App\Models\Purchase\GreigeProductionStartLine;
use App\Models\Purchase\PurchaseOrder;
use App\Models\Purchase\PurchaseOrderLine;
use App\Models\Receiving\ReceivingLine;
use App\Models\Yarn\YarnAllocation;
use App\Models\Yarn\YarnStockMovement;
use App\Support\Purchase\PurchaseOrderStages;
use App\Support\Purchase\PurchaseOrderStatus;
use App\Support\Purchase\PurchaseOrderType;
use App\Support\Qty\QtyHelper;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * 発注詳細が、決まり役の明細数量と発注全体の進捗名を別の場所に出すことを確認する。
 *
 * 画面側で足し算しない。開いただけでは保存しない。
 */
class GreigeProductionProgressShowTest extends TestCase
{
    use RefreshDatabase;
    use PreparesGreigeProductionStartOrders;

    /**
     * S4-02-01: 生産状況は明細、ヘッダーは発注全体。工程枠は出さない。保存しない。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_show_puts_line_qty_in_the_table_and_order_progress_in_kpis(): void
    {
        $order = $this->makeMixedAb();
        $skuA = (string) $order->lines[0]->greige?->sku;
        $skuB = (string) $order->lines[1]->greige?->sku;
        $before = $this->persistenceSnapshot();

        $html = $this->get(route('purchases.show', $order->id))->assertOk()->getContent();

        $this->assertStringNotContainsString('kpi__label">工程', $html);
        $productionKpi = $this->elementText($html, 'greige-kpi-production-progress');
        $receivingKpi = $this->elementText($html, 'greige-kpi-receiving-progress');
        $this->assertStringContainsString('生産進捗', $productionKpi);
        $this->assertStringContainsString('一部生産中', $productionKpi);
        $this->assertStringContainsString('入荷進捗', $receivingKpi);
        $this->assertStringContainsString('一部入荷', $receivingKpi);
        $this->assertStringNotContainsString('工程', $productionKpi);
        $this->assertStringNotContainsString('工程', $receivingKpi);

        $this->assertStatusRow($html, $skuA, [
            '発注数量' => '4.00',
            '未生産' => '0.00',
            '生産中' => '3.00',
            '入荷済み' => '1.00',
            '生産進捗' => '生産中',
            '入荷進捗' => '一部入荷',
        ]);
        $this->assertStatusRow($html, $skuB, [
            '発注数量' => '6.00',
            '未生産' => '6.00',
            '生産中' => '0.00',
            '入荷済み' => '0.00',
            '生産進捗' => '発注済',
            '入荷進捗' => '未入荷',
        ]);
        $this->assertSame($before, $this->persistenceSnapshot());
    }

    /**
     * S4-02-03 の詳細側: 全量入荷した範囲だけ生産進捗を出さない。入荷進捗の枠は残す。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_show_hides_production_progress_only_where_fully_received(): void
    {
        $mixed = $this->makeFullyReceivedMixed();
        $skuA = (string) $mixed->lines[0]->greige?->sku;
        $skuB = (string) $mixed->lines[1]->greige?->sku;
        $beforeMixed = $this->persistenceSnapshot();

        $mixedHtml = $this->get(route('purchases.show', $mixed->id))->assertOk()->getContent();

        $this->assertStringContainsString('一部生産中', $this->elementText($mixedHtml, 'greige-kpi-production-progress'));
        $this->assertStringContainsString('一部入荷', $this->elementText($mixedHtml, 'greige-kpi-receiving-progress'));
        $this->assertStatusRow($mixedHtml, $skuA, [
            '発注数量' => '4.00',
            '未生産' => '0.00',
            '生産中' => '0.00',
            '入荷済み' => '4.00',
            '生産進捗' => '',
            '入荷進捗' => '入荷済み',
        ]);
        $this->assertStatusRow($mixedHtml, $skuB, [
            '発注数量' => '6.00',
            '未生産' => '6.00',
            '生産中' => '0.00',
            '入荷済み' => '0.00',
            '生産進捗' => '発注済',
            '入荷進捗' => '未入荷',
        ]);
        $this->assertSame($beforeMixed, $this->persistenceSnapshot());

        $legacy = $this->makeLegacyFullyReceived();
        $skuLegacy = (string) $legacy->lines[0]->greige?->sku;
        $beforeLegacy = $this->persistenceSnapshot();

        $legacyHtml = $this->get(route('purchases.show', $legacy->id))->assertOk()->getContent();

        $productionKpi = $this->elementText($legacyHtml, 'greige-kpi-production-progress');
        $receivingKpi = $this->elementText($legacyHtml, 'greige-kpi-receiving-progress');
        $this->assertStringContainsString('生産進捗', $productionKpi);
        $this->assertStringContainsString('入荷進捗', $receivingKpi);
        $this->assertStringContainsString('入荷済み', $receivingKpi);
        $this->assertStringNotContainsString('発注済', $productionKpi);
        $this->assertStringNotContainsString('生産中', $productionKpi);
        $this->assertStringNotContainsString('一部生産中', $productionKpi);
        $this->assertStringNotContainsString('織編機投入済', $legacyHtml);
        $this->assertStatusRow($legacyHtml, $skuLegacy, [
            '発注数量' => '10.00',
            '未生産' => '10.00',
            '生産中' => '0.00',
            '入荷済み' => '10.00',
            '生産進捗' => '',
            '入荷進捗' => '入荷済み',
        ]);
        $this->assertSame($beforeLegacy, $this->persistenceSnapshot());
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
     * 生産状況の指定品番行が、列見出しどおりの数量・進捗になっていることを確認する。
     *
     * @param  string  $html  発注詳細の HTML
     * @param  string  $sku  行を見分ける品番
     * @param  array<string, string>  $expected  列見出し => 反数（小数2桁）または進捗名。空文字は生産進捗を出さない
     * @return void 合否は PHPUnit のアサーションで判定する
     */
    private function assertStatusRow(string $html, string $sku, array $expected): void
    {
        foreach ($expected as $header => $value) {
            $cell = $this->statusCell($html, $sku, $header);
            if (in_array($header, ['生産進捗', '入荷進捗'], true)) {
                $this->assertSame($value, $cell, $sku.' の '.$header);

                continue;
            }

            $this->assertSame(
                QtyHelper::formatTanCount((float) $value).'反',
                $cell,
                $sku.' の '.$header
            );
        }
    }

    /**
     * 生産状況表の、指定品番・列のセル文字列を返す。
     *
     * @param  string  $html  発注詳細の HTML
     * @param  string  $sku  行を見分ける品番
     * @param  string  $header  列見出し
     * @return string  セルの表示文字列
     */
    private function statusCell(string $html, string $sku, string $header): string
    {
        $xpath = $this->htmlXPath($html);
        $headers = $xpath->query('//table[@id="greige-production-status-table"]/thead//th');
        $this->assertNotFalse($headers);
        $index = 0;
        $found = null;
        foreach ($headers as $th) {
            if (trim($th->textContent) === $header) {
                $found = $index;
                break;
            }
            $index++;
        }
        $this->assertNotNull($found, $header.' の列がない');

        $row = $xpath->query('//table[@id="greige-production-status-table"]/tbody/tr[@data-sku="'.$sku.'"]')->item(0);
        $this->assertInstanceOf(DOMElement::class, $row, '品番 '.$sku.' の行がない');

        $cells = [];
        foreach ($row->childNodes as $child) {
            if ($child instanceof DOMElement && $child->tagName === 'td') {
                $cells[] = $child;
            }
        }
        $this->assertArrayHasKey($found, $cells);

        return trim($cells[$found]->textContent);
    }

    /**
     * 指定 id の要素の表示文字列を返す。
     *
     * @param  string  $html  画面全体の HTML
     * @param  string  $id  要素の id
     * @return string  該当要素のテキスト。無ければこのメソッドで失敗する
     */
    private function elementText(string $html, string $id): string
    {
        $xpath = $this->htmlXPath($html);
        $node = $xpath->query('//*[@id="'.$id.'"]')->item(0);
        $this->assertInstanceOf(DOMElement::class, $node, $id.' がない');

        return trim($node->textContent);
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
