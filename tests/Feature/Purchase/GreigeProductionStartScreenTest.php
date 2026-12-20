<?php

namespace Tests\Feature\Purchase;

use App\Models\Purchase\GreigeProductionStart;
use App\Models\Purchase\GreigeProductionStartLine;
use App\Models\Yarn\YarnAllocation;
use App\Models\Yarn\YarnStockMovement;
use App\Support\Purchase\PurchaseOrderStatus;
use App\Support\Purchase\PurchaseOrderType;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * 生産開始画面の確認用数量・入力・案内が、決まり役の明細数量に従うことを確認する。
 */
class GreigeProductionStartScreenTest extends TestCase
{
    use RefreshDatabase;
    use PreparesGreigeProductionStartOrders;

    /**
     * S2-02-01: 対象の発注情報を表示する。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_start_screen_shows_order_header(): void
    {
        $order = $this->makeGreigeOrder();
        $order->load('supplier');

        $response = $this->get($this->startUrl($order));

        $response->assertOk();
        $html = $response->getContent();
        $this->assertStringContainsString('発注番号', $html);
        $this->assertStringContainsString($order->code, $html);
        $this->assertStringContainsString('発注先', $html);
        $this->assertStringContainsString((string) $order->supplier?->name, $html);
        $this->assertStringContainsString('発注日', $html);
        $this->assertStringContainsString('2026-12-01', $html);
        $this->assertStringContainsString('納期', $html);
        $this->assertStringContainsString('2026-12-20', $html);
    }

    /**
     * S2-02-02: 明細ごとに確認用の数量を表示する。開始可能に入荷済を引かない。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_start_screen_shows_qty_columns_per_line(): void
    {
        $order = $this->makeMixedThreeLines();
        $skuA = (string) $order->lines[0]->greige?->sku;
        $skuB = (string) $order->lines[1]->greige?->sku;
        $skuC = (string) $order->lines[2]->greige?->sku;

        $html = $this->get($this->startUrl($order))->assertOk()->getContent();

        $this->assertLineQty($html, $skuA, '10.00', '3.00', '7.00', '2.00');
        $this->assertLineQty($html, $skuB, '8.00', '0.00', '8.00', '0.00');
        $this->assertLineQty($html, $skuC, '5.00', '5.00', '0.00', '3.00');
    }

    /**
     * S2-02-03: 開始可能が正の行だけ選び、今回開始を入力できる。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_start_screen_allows_input_on_selectable_lines_only(): void
    {
        $order = $this->makeMixedThreeLines();
        $skuA = (string) $order->lines[0]->greige?->sku;
        $skuB = (string) $order->lines[1]->greige?->sku;
        $skuC = (string) $order->lines[2]->greige?->sku;

        $html = $this->get($this->startUrl($order))->assertOk()->getContent();

        $this->assertLineSelectable($html, $skuA, true);
        $this->assertLineSelectable($html, $skuB, true);
        $this->assertLineSelectable($html, $skuC, false);
    }

    /**
     * S2-02-04: 案内・注意・操作ボタンを表示し、糸在庫と進捗は出さない。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_start_screen_shows_guidance_and_hides_yarn_and_progress(): void
    {
        $order = $this->makeGreigeOrder();
        $this->assertSame(0, YarnStockMovement::query()->count());

        $html = $this->get($this->startUrl($order))->assertOk()->getContent();

        $this->assertStringContainsString(
            '生産開始する明細を選択してください。数量は0.25反以上、0.25反刻みで入力してください。',
            $html,
        );
        $this->assertStringContainsString(
            '単位：反。開始可能数量は発注数量 − 累計生産開始数量。糸在庫は登録時に確認します。',
            $html,
        );
        $this->assertStringContainsString('登録すると糸の現在庫と引当数量が減少します。', $html);
        $this->assertStringContainsString('登録後の生産開始実績は修正・取消できません。', $html);
        $this->assertStringContainsString('キャンセル', $html);
        $this->assertStringContainsString('生産開始登録', $html);
        $this->assertStringNotContainsString('糸在庫が不足しています', $html);
        $this->assertStringNotContainsString('開始日', $html);
        $this->assertStringNotContainsString('type="date"', $html);
        $this->assertStringNotContainsString('一部生産中', $html);
        $this->assertStringNotContainsString('生産中', $html);
        $this->assertStringNotContainsString('未入荷', $html);
        $this->assertStringNotContainsString('一部入荷', $html);
        $this->assertStringNotContainsString('入荷済み', $html);
        $this->assertStringNotContainsString('生産中数量', $html);
    }

    /**
     * S2-02-05: キャンセルは同じ発注の詳細へ戻り、表は書かない。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_cancel_returns_to_detail_without_writing(): void
    {
        $order = $this->makeGreigeOrder();
        $before = $this->rowCounts();

        $screen = $this->get($this->startUrl($order));
        $screen->assertOk();
        $this->assertStringContainsString(
            'href="'.route('purchases.show', $order->id).'"',
            $screen->getContent(),
        );

        $detail = $this->get(route('purchases.show', $order->id));
        $detail->assertOk();
        $this->assertSame($before, $this->rowCounts());
    }

    /**
     * S2-02-06: 開くたびに新しい印を発行する。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_each_open_issues_a_new_request_id(): void
    {
        $order = $this->makeGreigeOrder();

        $first = $this->requestIdFrom($this->get($this->startUrl($order))->assertOk()->getContent());
        $second = $this->requestIdFrom($this->get($this->startUrl($order))->assertOk()->getContent());

        $this->assertMatchesRegularExpression(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i',
            $first,
        );
        $this->assertSame(36, strlen($first));
        $this->assertMatchesRegularExpression(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i',
            $second,
        );
        $this->assertSame(36, strlen($second));
        $this->assertNotSame($first, $second);
    }

    /**
     * S2-02-07: 開始可能 0.25 反を 0 にせず、その明細を選べる。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_start_screen_shows_quarter_tan_as_selectable(): void
    {
        $order = $this->makeOrder(PurchaseOrderType::GREIGE, PurchaseOrderStatus::ORDERED, [
            ['qty_tan' => '1.00'],
        ]);
        $this->addStartQty($order, $order->lines->first(), '0.75');
        $order = $order->fresh(['lines.greige']);
        $sku = (string) $order->lines->first()->greige?->sku;

        $html = $this->get($this->startUrl($order))->assertOk()->getContent();

        $this->assertSame('0.25', $this->qtyCell($html, $sku, '開始可能'));
        $this->assertLineSelectable($html, $sku, true);
    }

    /**
     * S2-02-08: 開始実績がない旧データの入荷済は、開始実績として扱わない。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_start_screen_treats_old_receiving_as_received_not_started(): void
    {
        $order = $this->makeOrder(
            PurchaseOrderType::GREIGE,
            PurchaseOrderStatus::PARTIAL,
            [['qty_tan' => '10.00', 'received_qty_tan' => '2.00']],
        );
        $this->addReceivingQty($order->lines->first(), '2.00');
        $sku = (string) $order->lines->first()->greige?->sku;

        $html = $this->get($this->startUrl($order))->assertOk()->getContent();

        $this->assertLineQty($html, $sku, '10.00', '0.00', '10.00', '2.00');
    }

    /**
     * 指定品番の行について、確認用数量の4列が期待どおりかを確認する。
     *
     * @param  string  $html  開始画面の HTML
     * @param  string  $sku  行を見分ける品番
     * @param  string  $qtyTan  発注
     * @param  string  $startedQtyTan  累計開始
     * @param  string  $unstartedQtyTan  開始可能
     * @param  string  $receivedQtyTan  入荷済
     * @return void 合否は PHPUnit のアサーションで判定する
     */
    private function assertLineQty(
        string $html,
        string $sku,
        string $qtyTan,
        string $startedQtyTan,
        string $unstartedQtyTan,
        string $receivedQtyTan,
    ): void {
        $this->assertSame($qtyTan, $this->qtyCell($html, $sku, '発注'));
        $this->assertSame($startedQtyTan, $this->qtyCell($html, $sku, '累計開始'));
        $this->assertSame($unstartedQtyTan, $this->qtyCell($html, $sku, '開始可能'));
        $this->assertSame($receivedQtyTan, $this->qtyCell($html, $sku, '入荷済'));
    }

    /**
     * 指定品番の行が選べるか（チェックと今回開始の入力）を確認する。
     *
     * @param  string  $html  開始画面の HTML
     * @param  string  $sku  行を見分ける品番
     * @param  bool  $selectable  選べるとき true
     * @return void 合否は PHPUnit のアサーションで判定する
     */
    private function assertLineSelectable(string $html, string $sku, bool $selectable): void
    {
        $row = $this->lineRow($html, $sku);
        $targetCell = $this->cellElement($row, $this->headerIndex($html, '対象'));
        $qtyCell = $this->cellElement($row, $this->headerIndex($html, '今回開始'));
        $checkbox = $this->firstInput($targetCell, 'checkbox');
        $qtyInput = $this->firstInput($qtyCell, 'number');

        $this->assertNotNull($checkbox, $sku.' に対象のチェックがある');
        if ($selectable) {
            $this->assertFalse($checkbox->hasAttribute('disabled'), $sku.' は選べる');
            $this->assertNotNull($qtyInput, $sku.' に今回開始の入力欄がある');
            $this->assertSame('', $qtyInput->getAttribute('value'));
        } else {
            $this->assertTrue($checkbox->hasAttribute('disabled'), $sku.' は選べない');
            $this->assertNull($qtyInput, $sku.' に今回開始の入力欄はない');
            $this->assertSame('—', trim($qtyCell->textContent));
        }
    }

    /**
     * 明細表の、指定品番・列のセル文字列を返す。
     *
     * @param  string  $html  開始画面の HTML
     * @param  string  $sku  行を見分ける品番
     * @param  string  $header  列見出し（発注・累計開始・開始可能・入荷済）
     * @return string  セルの表示文字列
     */
    private function qtyCell(string $html, string $sku, string $header): string
    {
        $row = $this->lineRow($html, $sku);

        return trim($this->cellElement($row, $this->headerIndex($html, $header))->textContent);
    }

    /**
     * 明細表から、指定品番の行を返す。
     *
     * @param  string  $html  開始画面の HTML
     * @param  string  $sku  行を見分ける品番
     * @return DOMElement  tbody の tr
     */
    private function lineRow(string $html, string $sku): DOMElement
    {
        $xpath = $this->htmlXPath($html);
        $skuIndex = $this->headerIndex($html, '品番') + 1;
        $rows = $xpath->query('//table[contains(@class,"data")]/tbody/tr');
        $this->assertNotFalse($rows);
        foreach ($rows as $row) {
            if (! $row instanceof DOMElement) {
                continue;
            }
            $skuCell = $xpath->query('./td['.$skuIndex.']', $row)->item(0);
            if ($skuCell instanceof DOMElement && trim($skuCell->textContent) === $sku) {
                return $row;
            }
        }

        $this->fail('品番 '.$sku.' の行がない');
    }

    /**
     * 明細表の列見出しの位置（0始まり）を返す。
     *
     * @param  string  $html  開始画面の HTML
     * @param  string  $header  列見出し
     * @return int  左からの位置
     */
    private function headerIndex(string $html, string $header): int
    {
        $xpath = $this->htmlXPath($html);
        $headers = $xpath->query('//table[contains(@class,"data")]/thead//th');
        $this->assertNotFalse($headers);
        $index = 0;
        foreach ($headers as $th) {
            if (trim($th->textContent) === $header) {
                return $index;
            }
            $index++;
        }

        $this->fail($header.' の列がない');
    }

    /**
     * 行の指定位置の td を返す。
     *
     * @param  DOMElement  $row  明細の tr
     * @param  int  $index  列の位置（0始まり）
     * @return DOMElement  td
     */
    private function cellElement(DOMElement $row, int $index): DOMElement
    {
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
     * セル内の、指定 type の最初の input を返す。無ければ null。
     *
     * @param  DOMElement  $cell  td
     * @param  string  $type  input の type
     * @return DOMElement|null  最初の input
     */
    private function firstInput(DOMElement $cell, string $type): ?DOMElement
    {
        $xpath = new DOMXPath($cell->ownerDocument);
        $found = $xpath->query('.//input[@type="'.$type.'"]', $cell)->item(0);

        return $found instanceof DOMElement ? $found : null;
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
     * 非表示項目 request_id の値を返す。
     *
     * @param  string  $html  開始画面の HTML
     * @return string  印
     */
    private function requestIdFrom(string $html): string
    {
        $xpath = $this->htmlXPath($html);
        $input = $xpath->query('//input[@name="request_id"]')->item(0);
        $this->assertInstanceOf(DOMElement::class, $input);

        return $input->getAttribute('value');
    }

    /**
     * 開始登録・開始実績・糸の増減・引当の件数を返す。
     *
     * @return array{starts: int, start_lines: int, movements: int, allocations: int}
     */
    private function rowCounts(): array
    {
        return [
            'starts' => GreigeProductionStart::query()->count(),
            'start_lines' => GreigeProductionStartLine::query()->count(),
            'movements' => YarnStockMovement::query()->count(),
            'allocations' => YarnAllocation::query()->count(),
        ];
    }
}
