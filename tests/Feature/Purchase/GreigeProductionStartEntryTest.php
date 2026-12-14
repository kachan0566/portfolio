<?php

namespace Tests\Feature\Purchase;

use App\Models\Purchase\PurchaseOrder;
use App\Models\Yarn\YarnStockMovement;
use App\Support\Purchase\GreigeProductionProgress;
use App\Support\Purchase\PurchaseOrderStatus;
use App\Support\Purchase\PurchaseOrderType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * 発注詳細の入口（生産状況と「生産開始」）が、決まり役と同じ判定に従うことを確認する。
 */
class GreigeProductionStartEntryTest extends TestCase
{
    use RefreshDatabase;
    use PreparesGreigeProductionStartOrders;

    /** 否のときに出す共通エラー */
    private const OPEN_ERROR = 'この発注では生産開始画面を開けません。';

    /**
     * S2-01-01: 条件をすべて満たすと可。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_show_offers_start_when_greige_ordered_has_unstarted_qty(): void
    {
        $order = $this->makeGreigeOrder();
        $this->assertSame(10.00, GreigeProductionProgress::forLine($order->lines->first())['unstarted_qty_tan']);
        $this->assertAllowedEntry($order);
    }

    /**
     * S2-01-02: 糸発注は否。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_show_hides_start_for_yarn_order(): void
    {
        $this->assertDeniedYarnOrProduct($this->makeOrder(
            PurchaseOrderType::YARN,
            PurchaseOrderStatus::ORDERED,
            [['qty_tan' => '10.00']],
        ));
    }

    /**
     * S2-01-03: 製品発注は否。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_show_hides_start_for_product_order(): void
    {
        $this->assertDeniedYarnOrProduct($this->makeOrder(
            PurchaseOrderType::PRODUCT,
            PurchaseOrderStatus::ORDERED,
            [['qty_tan' => '10.00']],
        ));
    }

    /**
     * S2-01-04: 下書きは否。生産状況の欄は残す。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_show_hides_start_for_draft_greige(): void
    {
        $this->assertDeniedGreige($this->makeGreigeOrder(['status' => PurchaseOrderStatus::DRAFT]));
    }

    /**
     * S2-01-15: キャンセル済みは残があっても否。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_show_hides_start_for_cancelled_greige(): void
    {
        $this->assertDeniedGreige($this->makeGreigeOrder(['status' => PurchaseOrderStatus::CANCELLED]));
    }

    /**
     * S2-01-05: 未生産が0なら否。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_show_hides_start_when_all_lines_are_fully_started(): void
    {
        $order = $this->makeGreigeOrder();
        $this->addStartQty($order, $order->lines->first(), '10.00');

        $this->assertDeniedGreige($order->fresh(['lines']));
    }

    /**
     * S2-01-06: 1件でも残れば可。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_show_offers_start_when_one_line_still_has_unstarted_qty(): void
    {
        $order = $this->makeOrder(PurchaseOrderType::GREIGE, PurchaseOrderStatus::ORDERED, [
            ['qty_tan' => '5.00'],
            ['qty_tan' => '3.00'],
        ]);
        $this->addStartQty($order, $order->lines[0], '5.00');

        $this->assertAllowedEntry($order->fresh(['lines']));
    }

    /**
     * S2-01-07: 分割開始の残りでも可。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_show_offers_start_when_line_is_partially_started(): void
    {
        $order = $this->makeGreigeOrder();
        $this->addStartQty($order, $order->lines->first(), '3.00');
        $order = $order->fresh(['lines']);

        $this->assertSame(7.00, GreigeProductionProgress::forLine($order->lines->first())['unstarted_qty_tan']);
        $this->assertAllowedEntry($order);
    }

    /**
     * S2-01-16: 一部入荷でも残があれば可。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_show_offers_start_when_partially_received_and_unstarted_remains(): void
    {
        $order = $this->makeOrder(
            PurchaseOrderType::GREIGE,
            PurchaseOrderStatus::PARTIAL,
            [['qty_tan' => '10.00', 'received_qty_tan' => '2.00']],
        );

        $this->assertSame(10.00, GreigeProductionProgress::forLine($order->lines->first())['unstarted_qty_tan']);
        $this->assertSame(2.00, GreigeProductionProgress::forLine($order->lines->first())['received_qty_tan']);
        $this->assertAllowedEntry($order);
    }

    /**
     * S2-01-08: 最小の残りでも可。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_show_offers_start_when_unstarted_qty_is_quarter_tan(): void
    {
        $order = $this->makeOrder(PurchaseOrderType::GREIGE, PurchaseOrderStatus::ORDERED, [
            ['qty_tan' => '1.00'],
        ]);
        $this->addStartQty($order, $order->lines->first(), '0.75');
        $order = $order->fresh(['lines']);

        $this->assertSame(0.25, GreigeProductionProgress::forLine($order->lines->first())['unstarted_qty_tan']);
        $this->assertAllowedEntry($order);
    }

    /**
     * S2-01-09: 糸不足では否にしない。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_show_offers_start_even_when_yarn_stock_is_empty(): void
    {
        $order = $this->makeGreigeOrder();
        $this->assertSame(0, YarnStockMovement::query()->count());

        $this->assertAllowedEntry($order);
    }

    /**
     * S2-01-12: 「生産開始」は生産状況の中にあり、編集の横にはない。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_start_link_is_inside_production_status_not_beside_edit(): void
    {
        $order = $this->makeGreigeOrder();
        $startUrl = $this->startUrl($order);

        $response = $this->get(route('purchases.show', $order->id));
        $html = $response->getContent();

        $response->assertOk();
        $this->assertMatchesRegularExpression(
            '/id="greige-production-status"[\s\S]*href="'.preg_quote($startUrl, '/').'"[\s\S]*生産開始/',
            $html,
        );
        $this->assertDoesNotMatchRegularExpression(
            '/id="purchase-show-actions"[\s\S]*生産開始[\s\S]*<\/div>/',
            $this->htmlFragment($html, 'purchase-show-actions'),
        );

        $this->get($startUrl)->assertOk()->assertSee('生産開始登録', false);
    }

    /**
     * 可の発注について、決まり役と詳細の入口が一致することを確認する。
     *
     * @param  PurchaseOrder  $order  判定対象の発注
     * @return void 合否は PHPUnit のアサーションで判定する
     */
    private function assertAllowedEntry(PurchaseOrder $order): void
    {
        $this->assertTrue(GreigeProductionProgress::canOpenStart($order));

        $response = $this->get(route('purchases.show', $order->id));
        $response->assertOk();
        $response->assertSee('id="greige-production-status"', false);
        $response->assertSee('生産開始', false);
        $response->assertSee($this->startUrl($order), false);
        $response->assertDontSee(self::OPEN_ERROR, false);
    }

    /**
     * 否の生機について、入口は出さず生産状況の欄は残ることを確認する。
     *
     * @param  PurchaseOrder  $order  判定対象の発注
     * @return void 合否は PHPUnit のアサーションで判定する
     */
    private function assertDeniedGreige(PurchaseOrder $order): void
    {
        $this->assertFalse(GreigeProductionProgress::canOpenStart($order));

        $response = $this->get(route('purchases.show', $order->id));
        $response->assertOk();
        $response->assertSee('id="greige-production-status"', false);
        $this->assertStringNotContainsString($this->startUrl($order), $response->getContent());
        $response->assertDontSee(self::OPEN_ERROR, false);
    }

    /**
     * 糸・製品について、入口も生産状況欄も出さないことを確認する。
     *
     * @param  PurchaseOrder  $order  判定対象の発注
     * @return void 合否は PHPUnit のアサーションで判定する
     */
    private function assertDeniedYarnOrProduct(PurchaseOrder $order): void
    {
        $this->assertFalse(GreigeProductionProgress::canOpenStart($order));

        $response = $this->get(route('purchases.show', $order->id));
        $response->assertOk();
        $response->assertDontSee('id="greige-production-status"', false);
        $response->assertDontSee('生産開始', false);
        $response->assertDontSee(self::OPEN_ERROR, false);
    }

    /**
     * 指定 id の要素の HTML 断片を返す。
     *
     * @param  string  $html  画面全体の HTML
     * @param  string  $id  要素の id
     * @return string  該当要素。無ければ空文字
     */
    private function htmlFragment(string $html, string $id): string
    {
        if (! preg_match('/id="'.preg_quote($id, '/').'"[^>]*>[\s\S]*?<\/div>/', $html, $matches)) {
            return '';
        }

        return $matches[0];
    }
}
