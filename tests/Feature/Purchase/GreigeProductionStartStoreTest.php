<?php

namespace Tests\Feature\Purchase;

use App\Models\Master\Greige;
use App\Models\Master\Material;
use App\Models\Purchase\GreigeProductionStart;
use App\Models\Purchase\GreigeProductionStartLine;
use App\Models\Purchase\PurchaseOrder;
use App\Models\Recipe\GreigeRecipe;
use App\Models\Recipe\GreigeRecipeLine;
use App\Models\Yarn\YarnAllocation;
use App\Models\Yarn\YarnStockMovement;
use App\Support\Purchase\PurchaseOrderStatus;
use App\Support\Purchase\PurchaseOrderType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * 生産開始の POST が、許可・対象・選択・数量の順で止まり、通っても保存しないことを確認する。
 */
class GreigeProductionStartStoreTest extends TestCase
{
    use RefreshDatabase;
    use PreparesGreigeProductionStartOrders;

    /** A の上部一文（0件以外） */
    private const A_HEADER = '入力内容に不備があります。今回の登録は全件中止されました。';

    /** 選択0件の案内 */
    private const A_NONE = '対象の明細を1件以上選んでください';

    /** 数量の形式・刻みの欄の理由 */
    private const A_FORMAT = '数量を、0.25反以上・0.25反刻みの数値で入力してください';

    /** 糸不足 B の案内。③では出さない */
    private const B_MESSAGE = '糸在庫が不足しています';

    /** 登録失敗 D の案内。③では出さない */
    private const D_MESSAGE = '登録できませんでした。内容は変わっていません。';

    /**
     * S2-03-01: 許可外項目があれば全体を拒否する。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_rejects_disallowed_keys_without_continuing(): void
    {
        $order = $this->makeGreigeOrder();
        $before = $this->dataSnapshot();
        $valid = $this->selectedLineBody($order, '1.00');

        $withPoId = $valid;
        $withPoId['purchase_order_id'] = $order->id;
        $this->assertRejectedWithoutAbd($this->post($this->startStoreUrl($order), $withPoId), $before);

        $withStartedAt = $valid;
        $withStartedAt['started_at'] = '2026-12-01';
        $this->assertRejectedWithoutAbd($this->post($this->startStoreUrl($order), $withStartedAt), $before);

        $withDisplayQty = $valid;
        $withDisplayQty['lines'][0]['unstarted_qty_tan'] = '10.00';
        $this->assertRejectedWithoutAbd($this->post($this->startStoreUrl($order), $withDisplayQty), $before);

        $this->assertPassed($this->post($this->startStoreUrl($order), $valid), $before);
    }

    /**
     * S2-03-02: CSRF で意図しない登録を防ぐ。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_rejects_post_without_csrf_token(): void
    {
        $order = $this->makeGreigeOrder();
        $before = $this->dataSnapshot();
        $this->enableCsrfProtection();
        $this->get($this->startUrl($order))->assertOk();

        $withoutToken = $this->selectedLineBody($order, '1.00');
        $this->assertRejectedWithoutAbd($this->post($this->startStoreUrl($order), $withoutToken), $before);

        $withToken = $withoutToken;
        $withToken['_token'] = csrf_token();
        $this->assertPassed($this->post($this->startStoreUrl($order), $withToken), $before);
    }

    /**
     * S2-03-03: 登録時点の発注の存在・種類・状態を確認する。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_rejects_non_target_orders(): void
    {
        $missingBody = $this->startPostBody([
            ['id' => 1, 'qty' => '1.00', 'selected' => true],
        ]);
        $missingBefore = $this->dataSnapshot();
        $this->assertRejectedWithoutAbd(
            $this->post(route('purchases.greige-production-start.store', 999999), $missingBody),
            $missingBefore,
        );

        $yarn = $this->makeOrder(PurchaseOrderType::YARN, PurchaseOrderStatus::ORDERED, [
            ['qty_tan' => '10.00'],
        ]);
        $yarnBefore = $this->dataSnapshot();
        $this->assertRejectedWithoutAbd(
            $this->post($this->startStoreUrl($yarn), $this->selectedLineBody($yarn, '1.00')),
            $yarnBefore,
        );

        $product = $this->makeOrder(PurchaseOrderType::PRODUCT, PurchaseOrderStatus::ORDERED, [
            ['qty_tan' => '10.00'],
        ]);
        $productBefore = $this->dataSnapshot();
        $this->assertRejectedWithoutAbd(
            $this->post($this->startStoreUrl($product), $this->selectedLineBody($product, '1.00')),
            $productBefore,
        );

        $draft = $this->makeGreigeOrder(['status' => PurchaseOrderStatus::DRAFT]);
        $draftBefore = $this->dataSnapshot();
        $this->assertRejectedWithoutAbd(
            $this->post($this->startStoreUrl($draft), $this->selectedLineBody($draft, '1.00')),
            $draftBefore,
        );
        $this->assertSame(PurchaseOrderStatus::DRAFT, (string) $draft->fresh()->status);

        $cancelled = $this->makeGreigeOrder();
        $this->get($this->startUrl($cancelled))->assertOk();
        $cancelled->update(['status' => PurchaseOrderStatus::CANCELLED]);
        $cancelledBefore = $this->dataSnapshot();
        $this->assertRejectedWithoutAbd(
            $this->post($this->startStoreUrl($cancelled), $this->selectedLineBody($cancelled, '1.00')),
            $cancelledBefore,
        );
    }

    /**
     * S2-03-04: 選んだ明細が発注に属することを確認する。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_rejects_when_selected_lines_do_not_belong_to_order(): void
    {
        $orderA = $this->makeGreigeOrder();
        $orderB = $this->makeGreigeOrder();
        $before = $this->dataSnapshot();
        $lineA = (int) $orderA->lines->first()->id;
        $lineB = (int) $orderB->lines->first()->id;

        $mixed = $this->startPostBody([
            ['id' => $lineA, 'qty' => '1.00', 'selected' => true],
            ['id' => $lineB, 'qty' => '1.00', 'selected' => true],
        ]);
        $this->assertRejectedWithoutAbd($this->post($this->startStoreUrl($orderA), $mixed), $before);

        $missing = $this->startPostBody([
            ['id' => $lineA, 'qty' => '1.00', 'selected' => true],
            ['id' => 999999, 'qty' => '1.00', 'selected' => true],
        ]);
        $this->assertRejectedWithoutAbd($this->post($this->startStoreUrl($orderA), $missing), $before);
    }

    /**
     * S2-03-05: 開始済み実績を修正・取消しない。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_does_not_update_or_delete_existing_start_lines(): void
    {
        $order = $this->makeMixedThreeLines();
        $existing = GreigeProductionStartLine::query()
            ->where('purchase_order_line_id', $order->lines[0]->id)
            ->firstOrFail();
        $existingId = (int) $existing->id;
        $existingQty = (string) $existing->qty_tan;
        $before = $this->dataSnapshot();

        $html = $this->get($this->startUrl($order))->assertOk()->getContent();
        $this->assertStringNotContainsString('name="started_qty_tan"', $html);
        $this->assertStringNotContainsString('name="greige_production_start_id"', $html);
        $this->assertSame([], $this->startMutationRoutes());

        $lineA = (int) $order->lines[0]->id;
        $lineB = (int) $order->lines[1]->id;
        $lineC = (int) $order->lines[2]->id;
        $response = $this->post($this->startStoreUrl($order), $this->startPostBody([
            ['id' => $lineA, 'qty' => '1.00', 'selected' => true],
            ['id' => $lineB, 'qty' => '', 'selected' => false],
            ['id' => $lineC, 'qty' => '', 'selected' => false],
        ]));
        $this->assertPassed($response, $before);

        $fresh = GreigeProductionStartLine::query()->findOrFail($existingId);
        $this->assertSame($existingId, (int) $fresh->id);
        $this->assertSame('3.00', (string) $fresh->qty_tan);
        $this->assertSame($existingQty, (string) $fresh->qty_tan);
    }

    /**
     * S2-03-06: 未選択行を除外する。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_ignores_unselected_lines_including_invalid_qty(): void
    {
        $order = $this->makeMixedThreeLines();
        $before = $this->dataSnapshot();
        $lineA = (int) $order->lines[0]->id;
        $lineB = (int) $order->lines[1]->id;
        $lineC = (int) $order->lines[2]->id;

        $leftoverOne = $this->startPostBody([
            ['id' => $lineA, 'qty' => '1.00', 'selected' => true],
            ['id' => $lineB, 'qty' => '1.00', 'selected' => false],
            ['id' => $lineC, 'qty' => '', 'selected' => false],
        ]);
        $this->assertPassed($this->post($this->startStoreUrl($order), $leftoverOne), $before);

        $leftoverOver = $this->startPostBody([
            ['id' => $lineA, 'qty' => '1.00', 'selected' => true],
            ['id' => $lineB, 'qty' => '99.00', 'selected' => false],
            ['id' => $lineC, 'qty' => '', 'selected' => false],
        ]);
        $over = $this->post($this->startStoreUrl($order), $leftoverOver);
        $this->assertPassed($over, $before);
        $this->assertStringNotContainsString('8反以下で入力してください', $over->getContent());
    }

    /**
     * S2-03-07: 選択0件を止める。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_rejects_when_no_line_is_selected(): void
    {
        $order = $this->makeGreigeOrder();
        $before = $this->dataSnapshot();
        $body = $this->startPostBody([
            ['id' => (int) $order->lines->first()->id, 'qty' => '1.00', 'selected' => false],
        ]);

        $response = $this->post($this->startStoreUrl($order), $body);
        $response->assertOk();
        $html = $response->getContent();
        $this->assertStringContainsString(self::A_NONE, $html);
        $this->assertStringNotContainsString(self::A_HEADER, $html);
        $this->assertStringNotContainsString('field-error', $html);
        $this->assertNoYarnBreakdown($html);
        $this->assertSame($before, $this->dataSnapshot());
    }

    /**
     * S2-03-08: 同じ明細の二重選択を止める。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_rejects_duplicate_selected_line_ids(): void
    {
        $order = $this->makeGreigeOrder();
        $before = $this->dataSnapshot();
        $lineId = (int) $order->lines->first()->id;
        $body = $this->startPostBody([
            ['id' => $lineId, 'qty' => '1.00', 'selected' => true],
            ['id' => $lineId, 'qty' => '1.00', 'selected' => true],
        ]);

        $response = $this->post($this->startStoreUrl($order), $body);
        $response->assertOk();
        $html = $response->getContent();
        $this->assertStringContainsString(self::A_HEADER, $html);
        $this->assertStringNotContainsString('field-error', $html);
        $this->assertSame($before, $this->dataSnapshot());
    }

    /**
     * S2-03-09: 数量の形式と刻みを確認する。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_rejects_invalid_qty_format_without_correcting(): void
    {
        $order = $this->makeGreigeOrder();
        $before = $this->dataSnapshot();
        $lineId = (int) $order->lines->first()->id;
        $invalids = ['', 'abc', '0', '-1', '0.1', '1.1', '1m'];

        foreach ($invalids as $qty) {
            $response = $this->post($this->startStoreUrl($order), $this->startPostBody([
                ['id' => $lineId, 'qty' => $qty, 'selected' => true],
            ]));
            $response->assertOk();
            $html = $response->getContent();
            $this->assertStringContainsString(self::A_HEADER, $html);
            $this->assertStringContainsString(self::A_FORMAT, $html);
            $this->assertStringContainsString('value="'.$qty.'"', $html);
            $this->assertNoYarnBreakdown($html);
            $this->assertSame($before, $this->dataSnapshot());
        }
    }

    /**
     * S2-03-10: 最小値と明細ごとの上限を確認する。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_accepts_min_and_line_limit_and_rejects_over(): void
    {
        $order = $this->makeOrder(PurchaseOrderType::GREIGE, PurchaseOrderStatus::ORDERED, [
            ['qty_tan' => '10.00'],
            ['qty_tan' => '8.00'],
        ]);
        $lineA = $order->lines[0];
        $lineB = $order->lines[1];
        $this->addStartQty($order, $lineA, '3.00', self::REQUEST_ID_P);
        $this->addStartQty($order, $lineA, '2.00', self::REQUEST_ID_Q);
        $this->addStartQty($order, $lineB, '1.00', self::REQUEST_ID_R);
        $order = $order->fresh(['lines.greige']);
        $before = $this->dataSnapshot();

        $min = $this->startPostBody([
            ['id' => (int) $lineA->id, 'qty' => '0.25', 'selected' => true],
            ['id' => (int) $lineB->id, 'qty' => '', 'selected' => false],
        ]);
        $this->assertPassed($this->post($this->startStoreUrl($order), $min), $before);

        $exact = $this->startPostBody([
            ['id' => (int) $lineA->id, 'qty' => '5.00', 'selected' => true],
            ['id' => (int) $lineB->id, 'qty' => '', 'selected' => false],
        ]);
        $this->assertPassed($this->post($this->startStoreUrl($order), $exact), $before);

        $over = $this->startPostBody([
            ['id' => (int) $lineA->id, 'qty' => '5.25', 'selected' => true],
            ['id' => (int) $lineB->id, 'qty' => '', 'selected' => false],
        ]);
        $response = $this->post($this->startStoreUrl($order), $over);
        $response->assertOk();
        $html = $response->getContent();
        $this->assertStringContainsString(self::A_HEADER, $html);
        $this->assertStringContainsString('5反以下で入力してください。', $html);
        $this->assertSame($before, $this->dataSnapshot());
    }

    /**
     * S2-03-11: 画面表示後の上限の変化を反映する。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_uses_limit_at_submit_time_not_screen_open(): void
    {
        $order = $this->makeGreigeOrder();
        $this->get($this->startUrl($order))->assertOk();
        $this->addStartQty($order, $order->lines->first(), '6.00', self::REQUEST_ID_Q);
        $beforeReduced = $this->dataSnapshot();
        $reduced = $this->post($this->startStoreUrl($order), $this->selectedLineBody($order, '10.00'));
        $reduced->assertOk();
        $this->assertStringContainsString(self::A_HEADER, $reduced->getContent());
        $this->assertStringContainsString('4反以下で入力してください。', $reduced->getContent());
        $this->assertSame($beforeReduced, $this->dataSnapshot());

        $zeroOrder = $this->makeGreigeOrder();
        $this->get($this->startUrl($zeroOrder))->assertOk();
        $this->addStartQty($zeroOrder, $zeroOrder->lines->first(), '10.00', self::REQUEST_ID_R);
        $beforeZero = $this->dataSnapshot();
        $zero = $this->post($this->startStoreUrl($zeroOrder), $this->selectedLineBody($zeroOrder, '1.00'));
        $zero->assertOk();
        $this->assertStringContainsString(self::A_HEADER, $zero->getContent());
        $this->assertStringContainsString('0反以下で入力してください。', $zero->getContent());
        $this->assertSame($beforeZero, $this->dataSnapshot());
    }

    /**
     * S2-03-12: 一括で止め、複数の不備を示す。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_stops_all_lines_and_shows_only_invalid_fields(): void
    {
        $order = $this->makeOrder(PurchaseOrderType::GREIGE, PurchaseOrderStatus::ORDERED, [
            ['qty_tan' => '10.00'],
            ['qty_tan' => '8.00'],
            ['qty_tan' => '5.00'],
        ]);
        foreach ($order->lines as $line) {
            $this->addRecipeWithEmptyStock($line->greige);
        }
        $before = $this->dataSnapshot();
        $body = $this->startPostBody([
            ['id' => (int) $order->lines[0]->id, 'qty' => '1.00', 'selected' => true],
            ['id' => (int) $order->lines[1]->id, 'qty' => '0.1', 'selected' => true],
            ['id' => (int) $order->lines[2]->id, 'qty' => '5.25', 'selected' => true],
        ]);

        $response = $this->post($this->startStoreUrl($order), $body);
        $response->assertOk();
        $html = $response->getContent();
        $this->assertStringContainsString(self::A_HEADER, $html);
        $this->assertStringContainsString(self::A_FORMAT, $html);
        $this->assertStringContainsString('5反以下で入力してください。', $html);
        $this->assertStringNotContainsString(self::B_MESSAGE, $html);
        $this->assertNoYarnBreakdown($html);
        $this->assertSame(1, substr_count($html, self::A_FORMAT));
        $this->assertSame($before, $this->dataSnapshot());
    }

    /**
     * S2-03-13: 有効な単独・一括・分割・追加開始を通す。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_passes_valid_single_bulk_split_and_additional_starts(): void
    {
        $single = $this->makeGreigeOrder();
        $singleBefore = $this->dataSnapshot();
        $this->assertPassed(
            $this->post($this->startStoreUrl($single), $this->selectedLineBody($single, '1.00')),
            $singleBefore,
        );

        $mixed = $this->makeMixedThreeLines();
        $mixedBefore = $this->dataSnapshot();
        $mixedBody = $this->startPostBody([
            ['id' => (int) $mixed->lines[0]->id, 'qty' => '1.00', 'selected' => true],
            ['id' => (int) $mixed->lines[1]->id, 'qty' => '2.00', 'selected' => true],
            ['id' => (int) $mixed->lines[2]->id, 'qty' => '', 'selected' => false],
        ]);
        $this->assertPassed($this->post($this->startStoreUrl($mixed), $mixedBody), $mixedBefore);

        $partial = $this->makeOrder(
            PurchaseOrderType::GREIGE,
            PurchaseOrderStatus::PARTIAL,
            [['qty_tan' => '10.00', 'received_qty_tan' => '2.00']],
        );
        $partialBefore = $this->dataSnapshot();
        $this->assertPassed(
            $this->post($this->startStoreUrl($partial), $this->selectedLineBody($partial, '1.00')),
            $partialBefore,
        );

        $six = $this->makeOrder(PurchaseOrderType::GREIGE, PurchaseOrderStatus::ORDERED, [
            ['qty_tan' => '1.00'],
            ['qty_tan' => '1.00'],
            ['qty_tan' => '1.00'],
            ['qty_tan' => '1.00'],
            ['qty_tan' => '1.00'],
            ['qty_tan' => '1.00'],
        ]);
        $sixBefore = $this->dataSnapshot();
        $sixRows = [];
        foreach ($six->lines as $line) {
            $sixRows[] = ['id' => (int) $line->id, 'qty' => '0.25', 'selected' => true];
        }
        $this->assertPassed($this->post($this->startStoreUrl($six), $this->startPostBody($sixRows)), $sixBefore);
    }

    /**
     * S2-03-14: 入力不備から同じ印でやり直せる。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_keeps_request_id_and_input_after_validation_error(): void
    {
        $order = $this->makeGreigeOrder();
        $before = $this->dataSnapshot();
        $lineId = (int) $order->lines->first()->id;
        $invalid = $this->startPostBody([
            ['id' => $lineId, 'qty' => '1.1', 'selected' => true],
        ], self::REQUEST_ID_P);

        $first = $this->post($this->startStoreUrl($order), $invalid);
        $first->assertOk();
        $html = $first->getContent();
        $this->assertStringContainsString(self::A_HEADER, $html);
        $this->assertStringContainsString('value="'.self::REQUEST_ID_P.'"', $html);
        $this->assertStringContainsString('value="1.1"', $html);
        $this->assertMatchesRegularExpression('/name="lines\[0\]\[selected\]"[^>]*checked/', $html);
        $this->assertSame($before, $this->dataSnapshot());

        $retry = $this->startPostBody([
            ['id' => $lineId, 'qty' => '1.00', 'selected' => true],
        ], self::REQUEST_ID_P);
        $this->assertPassed($this->post($this->startStoreUrl($order), $retry), $before);
    }

    /**
     * 1明細を選んだ正常な送信本文を返す。
     *
     * @param  PurchaseOrder  $order  明細が1件以上ある発注
     * @param  string  $qty  今回開始
     * @return array<string, mixed> POST 本文
     */
    private function selectedLineBody(PurchaseOrder $order, string $qty): array
    {
        return $this->startPostBody([
            ['id' => (int) $order->lines->first()->id, 'qty' => $qty, 'selected' => true],
        ]);
    }

    /**
     * 開始登録の POST 本文を作る。表示用の数量は付けない。
     *
     * @param  list<array{id: int, qty: mixed, selected?: bool}>  $lines  画面の行順
     * @param  string  $requestId  印
     * @return array<string, mixed> POST する配列
     */
    private function startPostBody(array $lines, string $requestId = self::REQUEST_ID_P): array
    {
        $rows = [];
        foreach ($lines as $index => $line) {
            $row = [
                'purchase_order_line_id' => $line['id'],
                'qty_tan' => $line['qty'],
            ];
            if (($line['selected'] ?? false) === true) {
                $row['selected'] = '1';
            }
            $rows[$index] = $row;
        }

        return [
            'request_id' => $requestId,
            'lines' => $rows,
        ];
    }

    /**
     * PHPUnit では外れる CSRF 保護を、この条件だけ有効にする。
     *
     * @return void 以降のリクエストで CSRF を見る
     */
    private function enableCsrfProtection(): void
    {
        $this->app['env'] = 'local';
    }

    /**
     * 受付拒否であり、A／B／D にも保存にもしないことを確認する。
     *
     * @param  TestResponse  $response  POST の応答
     * @param  array<string, mixed>  $before  操作前の件数と値
     * @return void 合否は PHPUnit のアサーションで判定する
     */
    private function assertRejectedWithoutAbd(TestResponse $response, array $before): void
    {
        $this->assertFalse($response->isSuccessful());
        $html = (string) $response->getContent();
        $this->assertStringNotContainsString(self::A_HEADER, $html);
        $this->assertStringNotContainsString(self::A_NONE, $html);
        $this->assertStringNotContainsString(self::B_MESSAGE, $html);
        $this->assertStringNotContainsString(self::D_MESSAGE, $html);
        $this->assertSame($before, $this->dataSnapshot());
    }

    /**
     * 通過であり、A／B／D にも保存にもしないことを確認する。
     *
     * @param  TestResponse  $response  POST の応答
     * @param  array<string, mixed>  $before  操作前の件数と値
     * @return void 合否は PHPUnit のアサーションで判定する
     */
    private function assertPassed(TestResponse $response, array $before): void
    {
        $response->assertOk();
        $html = $response->getContent();
        $this->assertStringNotContainsString(self::A_HEADER, $html);
        $this->assertStringNotContainsString(self::A_NONE, $html);
        $this->assertStringNotContainsString(self::A_FORMAT, $html);
        $this->assertStringNotContainsString('反以下で入力してください', $html);
        $this->assertStringNotContainsString(self::B_MESSAGE, $html);
        $this->assertStringNotContainsString(self::D_MESSAGE, $html);
        $this->assertSame($before, $this->dataSnapshot());
    }

    /**
     * 糸の内訳表が出ていないことを確認する。
     *
     * @param  string  $html  画面の HTML
     * @return void 合否は PHPUnit のアサーションで判定する
     */
    private function assertNoYarnBreakdown(string $html): void
    {
        $this->assertStringNotContainsString(self::B_MESSAGE, $html);
        $this->assertStringNotContainsString('必要糸量', $html);
    }

    /**
     * 開始の更新・削除ルートが無いかを返す。
     *
     * @return list<string> あればメソッドと URI。無ければ空
     */
    private function startMutationRoutes(): array
    {
        $found = [];
        foreach (Route::getRoutes() as $route) {
            if (! str_contains($route->uri(), 'greige-production-start')) {
                continue;
            }
            foreach ($route->methods() as $method) {
                if (in_array($method, ['PUT', 'PATCH', 'DELETE'], true)) {
                    $found[] = $method.' '.$route->uri();
                }
            }
        }

        return $found;
    }

    /**
     * レシピがあり実在庫 0 kg の状態を、生機1件に付ける。
     *
     * @param  Greige|null  $greige  明細の生機。無ければ何もしない
     * @return void 行の追加だけ行う
     */
    private function addRecipeWithEmptyStock(?Greige $greige): void
    {
        if ($greige === null) {
            return;
        }

        $material = Material::query()->create([
            'sku' => 'Y-S2-'.bin2hex(random_bytes(3)),
            'type' => Material::TYPE_YARN,
            'name' => 'テスト糸',
            'unit' => 'kg',
        ]);
        $recipe = GreigeRecipe::query()->create([
            'greige_id' => $greige->id,
            'loss_rate' => 0.03,
            'weaving_cost' => 100,
        ]);
        GreigeRecipeLine::query()->create([
            'greige_recipe_id' => $recipe->id,
            'material_id' => $material->id,
            'qty_per_m' => 0.2000,
        ]);
    }

    /**
     * 開始登録・開始実績・糸の増減・引当の件数と値を返す。
     *
     * @return array<string, mixed> 操作前後の比較用
     */
    private function dataSnapshot(): array
    {
        return [
            'starts' => GreigeProductionStart::query()->orderBy('id')->get(['id', 'request_id', 'purchase_order_id'])->toArray(),
            'start_lines' => GreigeProductionStartLine::query()->orderBy('id')->get(['id', 'greige_production_start_id', 'purchase_order_line_id', 'qty_tan'])->toArray(),
            'movements' => YarnStockMovement::query()->orderBy('id')->get(['id', 'material_id', 'qty_kg'])->toArray(),
            'allocations' => YarnAllocation::query()->orderBy('id')->get(['id', 'purchase_order_id', 'material_id', 'qty_kg'])->toArray(),
        ];
    }
}
