<?php

namespace Tests\Feature\Receiving;

use App\Models\Purchase\GreigeProductionStartLine;
use App\Support\Purchase\PurchaseOrderStatus;
use App\Support\Purchase\PurchaseOrderType;
use App\Support\Qty\QtyHelper;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Purchase\PreparesGreigeProductionStartOrders;
use Tests\TestCase;

/**
 * 生機入荷画面 GET が、決まり役の入荷可能で待ち一覧と明細を出すことを確認する。
 */
class GreigeReceivingCreateTest extends TestCase
{
    use RefreshDatabase;
    use PreparesGreigeProductionStartOrders;
    use AssertsGreigeReceivingSpec;

    /**
     * S3-01-01: 入荷可能が正の生機だけ待ち一覧と対象発注に出す。列名は入荷可能。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_waiting_list_shows_only_orders_with_receivable_qty(): void
    {
        $receivable = $this->makeGreigeOrder();
        $this->addStartQty($receivable, $receivable->lines[0], '4.00');

        $noStart = $this->makeGreigeOrder();

        $startedAllReceived = $this->makeOrder(PurchaseOrderType::GREIGE, PurchaseOrderStatus::ORDERED, [
            ['qty_tan' => '10.00'],
        ]);
        $this->addStartQty($startedAllReceived, $startedAllReceived->lines[0], '4.00', self::REQUEST_ID_Q);
        $this->addReceivingQty($startedAllReceived->lines[0], '4.00');

        $html = $this->get(route('receivings.create', ['type' => PurchaseOrderType::GREIGE]))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('>入荷可能<', $html);
        $this->assertStringContainsString($receivable->code, $html);
        $this->assertStringContainsString('value="'.$receivable->id.'"', $html);
        $this->assertStringNotContainsString($noStart->code, $html);
        $this->assertStringNotContainsString($startedAllReceived->code, $html);
    }

    /**
     * S3-01-02: 1明細の発注では、待ち一覧・対象発注・明細 JSON が同じ入荷可能を出す。0.25反は落とさない。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_receivable_qty_uses_started_minus_received_not_order_remaining(): void
    {
        $order = $this->makeOrder(PurchaseOrderType::GREIGE, PurchaseOrderStatus::ORDERED, [
            ['qty_tan' => '10.00', 'received_qty_tan' => '9.00'],
        ]);
        $line = $order->lines[0];
        $this->addStartQty($order, $line, '2.00', self::REQUEST_ID_P);
        $this->addStartQty($order, $line, '4.00', self::REQUEST_ID_Q);
        $this->addReceivingQty($line, '2.00');

        $fraction = $this->makeOrder(PurchaseOrderType::GREIGE, PurchaseOrderStatus::ORDERED, [
            ['qty_tan' => '10.00'],
        ]);
        $this->addStartQty($fraction, $fraction->lines[0], '0.25', self::REQUEST_ID_R);

        $html = $this->get(route('receivings.create', ['type' => PurchaseOrderType::GREIGE]))
            ->assertOk()
            ->getContent();

        $fourTan = QtyHelper::formatTanCount(4.0).'反';
        $this->assertStringContainsString($order->code, $html);
        $this->assertStringContainsString($fourTan, $html);
        $this->assertStringContainsString('入荷可能 '.$fourTan, $html);

        $lines = $this->poLinesFromCreateHtml($html);
        $this->assertSame(4.0, (float) $lines[(string) $order->id][0]['remaining_tan']);
        $this->assertTrue($lines[(string) $order->id][0]['selectable']);
        $this->assertSame((int) $line->id, (int) $lines[(string) $order->id][0]['id']);

        $this->assertStringContainsString($fraction->code, $html);
        $this->assertStringContainsString(QtyHelper::formatTanCount(0.25).'反', $html);
        $this->assertSame(0.25, (float) $lines[(string) $fraction->id][0]['remaining_tan']);
        $this->assertTrue($lines[(string) $fraction->id][0]['selectable']);
    }

    /**
     * S3-01-03: 同じ発注の明細欄は、入荷可能が正の行だけ選べる。0 の行は残して選べない。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_line_json_keeps_zero_rows_but_marks_them_unselectable(): void
    {
        $order = $this->makeReceivingMixedLines();
        $skuA = (string) $order->lines[0]->greige?->sku;
        $skuB = (string) $order->lines[1]->greige?->sku;
        $skuC = (string) $order->lines[2]->greige?->sku;
        $skuD = (string) $order->lines[3]->greige?->sku;

        $html = $this->get(route('receivings.create', ['type' => PurchaseOrderType::GREIGE]))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString($order->code, $html);
        $this->assertStringContainsString('value="'.$order->id.'"', $html);

        $rows = $this->poLinesFromCreateHtml($html)[(string) $order->id];
        $bySku = [];
        foreach ($rows as $row) {
            $bySku[$row['sku']] = $row;
        }

        $this->assertTrue($bySku[$skuA]['selectable']);
        $this->assertEqualsWithDelta(1.0, (float) $bySku[$skuA]['remaining_tan'], 0.0001);
        $this->assertFalse($bySku[$skuB]['selectable']);
        $this->assertEqualsWithDelta(0.0, (float) $bySku[$skuB]['remaining_tan'], 0.0001);
        $this->assertTrue($bySku[$skuC]['selectable']);
        $this->assertEqualsWithDelta(2.0, (float) $bySku[$skuC]['remaining_tan'], 0.0001);
        $this->assertFalse($bySku[$skuD]['selectable']);
        $this->assertEqualsWithDelta(0.0, (float) $bySku[$skuD]['remaining_tan'], 0.0001);
    }

    /**
     * S3-01-04: 開始の無い旧入荷は入荷可能 0 とし、開始実績は作らない。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_old_receiving_without_start_is_not_receivable(): void
    {
        $onlyOld = $this->makeOrder(PurchaseOrderType::GREIGE, PurchaseOrderStatus::ORDERED, [
            ['qty_tan' => '10.00', 'received_qty_tan' => '2.00'],
        ]);
        $this->addReceivingQty($onlyOld->lines[0], '2.00');

        $mixed = $this->makeOrder(PurchaseOrderType::GREIGE, PurchaseOrderStatus::ORDERED, [
            ['qty_tan' => '10.00', 'received_qty_tan' => '2.00'],
            ['qty_tan' => '8.00'],
        ]);
        $this->addReceivingQty($mixed->lines[0], '2.00');
        $this->addStartQty($mixed, $mixed->lines[1], '3.00', self::REQUEST_ID_Q);
        $startLineCount = GreigeProductionStartLine::query()->count();

        $html = $this->get(route('receivings.create', ['type' => PurchaseOrderType::GREIGE]))
            ->assertOk()
            ->getContent();

        $this->assertStringNotContainsString($onlyOld->code, $html);
        $this->assertStringContainsString($mixed->code, $html);
        $this->assertSame(0, GreigeProductionStartLine::query()->where('purchase_order_line_id', $onlyOld->lines[0]->id)->count());
        $this->assertSame($startLineCount, GreigeProductionStartLine::query()->count());

        $rows = $this->poLinesFromCreateHtml($html)[(string) $mixed->id];
        $byId = [];
        foreach ($rows as $row) {
            $byId[(int) $row['id']] = $row;
        }
        $this->assertFalse($byId[(int) $mixed->lines[0]->id]['selectable']);
        $this->assertEqualsWithDelta(0.0, (float) $byId[(int) $mixed->lines[0]->id]['remaining_tan'], 0.0001);
        $this->assertTrue($byId[(int) $mixed->lines[1]->id]['selectable']);
        $this->assertEqualsWithDelta(3.0, (float) $byId[(int) $mixed->lines[1]->id]['remaining_tan'], 0.0001);
    }

    /**
     * S3-01-05: 専用画面は作らず、今の入荷画面で入荷日と実測の欄がある。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_create_uses_existing_receiving_screen(): void
    {
        $order = $this->makeGreigeOrder();
        $this->addStartQty($order, $order->lines[0], '4.00');

        $html = $this->get(route('receivings.create', ['type' => PurchaseOrderType::GREIGE]))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('入荷登録', $html);
        $this->assertStringContainsString('name="date"', $html);
        $this->assertStringContainsString('入荷を登録', $html);
        $this->assertStringContainsString('receiving-multi-lines.js', $html);
        $this->assertStringContainsString('name="po_id"', $html);
        $this->assertStringNotContainsString('greige-production-start', $html);
    }

    /**
     * S3-01-06: 画面を開いただけでは保存せず、発注も止めない。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_opening_the_screen_does_not_write_or_lock(): void
    {
        $this->makeGreigeOrder();
        $beforeEmpty = $this->receivingDataSnapshot();
        $this->get(route('receivings.create', ['type' => PurchaseOrderType::GREIGE]))->assertOk();
        $this->get(route('receivings.create', ['type' => PurchaseOrderType::GREIGE]))->assertOk();
        $this->assertSame($beforeEmpty, $this->receivingDataSnapshot());

        $withReceivable = $this->makeGreigeOrder();
        $this->addStartQty($withReceivable, $withReceivable->lines[0], '4.00');
        $beforeReceivable = $this->receivingDataSnapshot();
        $this->get(route('receivings.create', ['type' => PurchaseOrderType::GREIGE]))->assertOk();
        $this->get(route('receivings.create', ['type' => PurchaseOrderType::GREIGE]))->assertOk();
        $this->assertSame($beforeReceivable, $this->receivingDataSnapshot());

        $this->assertCreateDoesNotLock();
    }

    /**
     * R-08-01: 糸の入荷画面に、生機用の入荷可能判定が適用されない。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_yarn_create_keeps_remaining_kg_not_greige_receivable(): void
    {
        $order = $this->makeYarnRemaining100Kg();

        $html = $this->get(route('receivings.create', ['type' => PurchaseOrderType::YARN]))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString($order->code, $html);
        $this->assertStringContainsString('value="'.$order->id.'"', $html);
        $this->assertStringContainsString('残 100.00 kg', $html);
        $this->assertStringNotContainsString('>入荷可能<', $html);
        $this->assertStringNotContainsString('入荷可能 0', $html);
    }

    /**
     * R-10-01: 製品の入荷画面に、生機用の入荷可能判定が適用されない。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_product_create_still_uses_remaining_tan(): void
    {
        $order = $this->makeOrder(PurchaseOrderType::PRODUCT, PurchaseOrderStatus::PARTIAL, [
            ['qty_tan' => '4.00', 'received_qty_tan' => '2.00'],
        ]);

        $html = $this->get(route('receivings.create', ['type' => PurchaseOrderType::PRODUCT]))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString($order->code, $html);
        $this->assertStringContainsString('>残数<', $html);
        $this->assertStringContainsString('残 '.QtyHelper::formatTanCount(2.0).'反', $html);
        $this->assertStringNotContainsString('>入荷可能<', $html);
        $this->assertStringNotContainsString('入荷可能 0', $html);
    }

    /**
     * 入荷画面 HTML の poLines JSON を配列にする。
     *
     * @param  string  $html  create の HTML
     * @return array<string, list<array<string, mixed>>>  発注IDごとの明細メタ
     */
    private function poLinesFromCreateHtml(string $html): array
    {
        $matched = preg_match('/poLines:\s*(\{.*?\})\s*,\s*type:/s', $html, $matches);
        $this->assertSame(1, $matched, 'poLines JSON が見つからない');
        $decoded = json_decode($matches[1], true);
        $this->assertIsArray($decoded);

        return $decoded;
    }
}
