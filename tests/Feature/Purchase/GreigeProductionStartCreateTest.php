<?php

namespace Tests\Feature\Purchase;

use App\Models\Purchase\GreigeProductionStart;
use App\Models\Purchase\GreigeProductionStartLine;
use App\Models\Yarn\YarnAllocation;
use App\Models\Yarn\YarnStockMovement;
use App\Support\Purchase\PurchaseOrderStatus;
use App\Support\Purchase\PurchaseOrderType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * 生産開始画面を開く GET が、可なら開始画面、否なら詳細へ戻すことを確認する。
 */
class GreigeProductionStartCreateTest extends TestCase
{
    use RefreshDatabase;
    use PreparesGreigeProductionStartOrders;

    /** 否のときに出す共通エラー */
    private const OPEN_ERROR = 'この発注では生産開始画面を開けません。';

    /**
     * S2-01-10: 可なら開始画面に進み、共通エラーは出ない。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_allowed_order_opens_the_start_screen(): void
    {
        $order = $this->makeGreigeOrder();

        $response = $this->get($this->startUrl($order));

        $response->assertOk();
        $response->assertSee('生産開始登録', false);
        $response->assertSee('name="request_id"', false);
        $response->assertDontSee(self::OPEN_ERROR, false);
        $this->assertStringNotContainsString(route('purchases.show', $order->id), $response->headers->get('Location') ?? '');
    }

    /**
     * S2-01-11: 否なら開始画面にせず、詳細へ戻して共通エラーを1回出す。印は出さない。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_denied_orders_redirect_to_detail_with_common_error(): void
    {
        $yarn = $this->makeOrder(PurchaseOrderType::YARN, PurchaseOrderStatus::ORDERED, [
            ['qty_tan' => '10.00'],
        ]);
        $product = $this->makeOrder(PurchaseOrderType::PRODUCT, PurchaseOrderStatus::ORDERED, [
            ['qty_tan' => '10.00'],
        ]);
        $draft = $this->makeGreigeOrder(['status' => PurchaseOrderStatus::DRAFT]);
        $cancelled = $this->makeGreigeOrder(['status' => PurchaseOrderStatus::CANCELLED]);
        $fullyStarted = $this->makeGreigeOrder();
        $this->addStartQty($fullyStarted, $fullyStarted->lines->first(), '10.00');
        $fullyStarted = $fullyStarted->fresh(['lines']);

        foreach ([$yarn, $product, $draft, $cancelled, $fullyStarted] as $order) {
            $response = $this->get($this->startUrl($order));

            $response->assertRedirect(route('purchases.show', $order->id));
            $response->assertSessionHas('error', self::OPEN_ERROR);

            $detail = $this->followRedirects($response);
            $html = $detail->getContent();
            $this->assertSame(1, substr_count($html, self::OPEN_ERROR), '共通エラーは1回だけ');
            $detail->assertDontSee('生産開始登録', false);
            $detail->assertDontSee('name="request_id"', false);
            $detail->assertDontSee('入力内容に不備があります', false);
            $detail->assertDontSee('糸在庫が不足しています', false);
            $detail->assertDontSee('登録できませんでした', false);

            if ($order->type === PurchaseOrderType::GREIGE) {
                $detail->assertSee('id="greige-production-status"', false);
                $this->assertStringNotContainsString($this->startUrl($order), $html);
            } else {
                $detail->assertDontSee('id="greige-production-status"', false);
            }
        }
    }

    /**
     * S2-01-17: 否で詳細へ戻ったあと、詳細を開き直すと共通エラーは出ない。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_common_error_does_not_remain_on_the_next_detail_view(): void
    {
        $order = $this->makeGreigeOrder();
        $this->addStartQty($order, $order->lines->first(), '10.00');
        $order = $order->fresh(['lines']);

        $denied = $this->get($this->startUrl($order));
        $denied->assertRedirect(route('purchases.show', $order->id));
        $this->followRedirects($denied);

        $again = $this->get(route('purchases.show', $order->id));
        $again->assertOk();
        $again->assertDontSee(self::OPEN_ERROR, false);
        $again->assertSee('id="greige-production-status"', false);
        $this->assertStringNotContainsString($this->startUrl($order), $again->getContent());
    }

    /**
     * S2-01-14: 開始画面を開く GET では、可・否どちらも表を書かない。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_opening_the_start_screen_does_not_write_rows(): void
    {
        $allowed = $this->makeGreigeOrder();
        $denied = $this->makeGreigeOrder();
        $this->addStartQty($denied, $denied->lines->first(), '10.00');
        $denied = $denied->fresh(['lines']);

        foreach ([$allowed, $denied] as $order) {
            $before = $this->rowCounts();
            $this->get($this->startUrl($order));
            $this->assertSame($before, $this->rowCounts());
        }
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
