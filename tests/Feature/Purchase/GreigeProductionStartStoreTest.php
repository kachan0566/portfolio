<?php

namespace Tests\Feature\Purchase;

use App\Models\Master\Greige;
use App\Models\Master\Material;
use App\Models\Purchase\GreigeProductionStart;
use App\Models\Purchase\GreigeProductionStartLine;
use App\Models\Purchase\PurchaseOrder;
use App\Models\Receiving\Receiving;
use App\Models\Receiving\ReceivingLine;
use App\Models\Recipe\GreigeRecipe;
use App\Models\Recipe\GreigeRecipeLine;
use App\Models\Yarn\YarnAllocation;
use App\Models\Yarn\YarnStockMovement;
use App\Services\Purchase\GreigeProductionStartRegistrar;
use App\Services\Yarn\YarnStockMovementRecorder;
use App\Support\Purchase\PurchaseOrderStatus;
use App\Support\Purchase\PurchaseOrderType;
use App\Support\Yarn\YarnInventory;
use App\Support\Yarn\YarnMovementReference;
use App\Support\Yarn\YarnMovementType;
use InvalidArgumentException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * 生産開始の POST が、許可・対象・選択・数量の順で止まり、通れば保存して発注詳細へ戻ることを確認する。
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

    /** B の上部一文 */
    private const B_HEADER = '糸在庫が不足しています。今回の登録は全件中止されました。開始数量を修正して再登録してください。';

    /** 登録失敗 D の案内。③では出さない */
    private const D_MESSAGE = '登録できませんでした。内容は変わっていません。';

    /** D の上部一文 */
    private const D_HEADER = '登録できませんでした。内容は変わっていません。もう一度「生産開始登録」を押してください。';

    /** 成功時の案内 */
    private const SUCCESS_MESSAGE = '生産開始を登録しました。';

    /**
     * S2-03-01: 許可外項目があれば全体を拒否する。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_rejects_disallowed_keys_without_continuing(): void
    {
        $order = $this->makeGreigeOrder();
        $this->addRecipesWithEnoughStock($order);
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

        $this->assertSucceeded($this->post($this->startStoreUrl($order), $valid), $order, $before);
    }

    /**
     * S2-03-02: CSRF で意図しない登録を防ぐ。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_rejects_post_without_csrf_token(): void
    {
        $order = $this->makeGreigeOrder();
        $this->addRecipesWithEnoughStock($order);
        $before = $this->dataSnapshot();
        $this->enableCsrfProtection();
        $this->get($this->startUrl($order))->assertOk();

        $withoutToken = $this->selectedLineBody($order, '1.00');
        $this->assertRejectedWithoutAbd($this->post($this->startStoreUrl($order), $withoutToken), $before);

        $withToken = $withoutToken;
        $withToken['_token'] = csrf_token();
        $this->assertSucceeded($this->post($this->startStoreUrl($order), $withToken), $order, $before);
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
        $this->addRecipesWithEnoughStock($order);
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
        ], $this->newRequestId()));
        $this->assertSucceeded($response, $order, $before);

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
        $this->addRecipesWithEnoughStock($order);
        $before = $this->dataSnapshot();
        $lineA = (int) $order->lines[0]->id;
        $lineB = (int) $order->lines[1]->id;
        $lineC = (int) $order->lines[2]->id;

        $leftoverOne = $this->startPostBody([
            ['id' => $lineA, 'qty' => '1.00', 'selected' => true],
            ['id' => $lineB, 'qty' => '1.00', 'selected' => false],
            ['id' => $lineC, 'qty' => '', 'selected' => false],
        ], $this->newRequestId());
        $this->assertSucceeded($this->post($this->startStoreUrl($order), $leftoverOne), $order, $before);

        $leftoverOver = $this->startPostBody([
            ['id' => $lineA, 'qty' => '1.00', 'selected' => true],
            ['id' => $lineB, 'qty' => '99.00', 'selected' => false],
            ['id' => $lineC, 'qty' => '', 'selected' => false],
        ], $this->newRequestId());
        $over = $this->post($this->startStoreUrl($order), $leftoverOver);
        $this->assertSucceeded($over, $order, $before);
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
        $minOrder = $this->makeOrderWithLineARemainingFive();
        $minBefore = $this->dataSnapshot();
        $min = $this->startPostBody([
            ['id' => (int) $minOrder->lines[0]->id, 'qty' => '0.25', 'selected' => true],
            ['id' => (int) $minOrder->lines[1]->id, 'qty' => '', 'selected' => false],
        ], $this->newRequestId());
        $this->assertSucceeded($this->post($this->startStoreUrl($minOrder), $min), $minOrder, $minBefore);

        $exactOrder = $this->makeOrderWithLineARemainingFive();
        $exactBefore = $this->dataSnapshot();
        $exact = $this->startPostBody([
            ['id' => (int) $exactOrder->lines[0]->id, 'qty' => '5.00', 'selected' => true],
            ['id' => (int) $exactOrder->lines[1]->id, 'qty' => '', 'selected' => false],
        ], $this->newRequestId());
        $this->assertSucceeded($this->post($this->startStoreUrl($exactOrder), $exact), $exactOrder, $exactBefore);

        $overOrder = $this->makeOrderWithLineARemainingFive();
        $overBefore = $this->dataSnapshot();
        $over = $this->startPostBody([
            ['id' => (int) $overOrder->lines[0]->id, 'qty' => '5.25', 'selected' => true],
            ['id' => (int) $overOrder->lines[1]->id, 'qty' => '', 'selected' => false],
        ]);
        $response = $this->post($this->startStoreUrl($overOrder), $over);
        $response->assertOk();
        $html = $response->getContent();
        $this->assertStringContainsString(self::A_HEADER, $html);
        $this->assertStringContainsString('5反以下で入力してください。', $html);
        $this->assertSame($overBefore, $this->dataSnapshot());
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
        $this->addRecipesWithEnoughStock($single);
        $singleBefore = $this->dataSnapshot();
        $this->assertSucceeded(
            $this->post($this->startStoreUrl($single), $this->selectedLineBody($single, '1.00', $this->newRequestId())),
            $single,
            $singleBefore,
        );

        $mixed = $this->makeMixedThreeLines();
        $this->addRecipesWithEnoughStock($mixed);
        $mixedBefore = $this->dataSnapshot();
        $mixedBody = $this->startPostBody([
            ['id' => (int) $mixed->lines[0]->id, 'qty' => '1.00', 'selected' => true],
            ['id' => (int) $mixed->lines[1]->id, 'qty' => '2.00', 'selected' => true],
            ['id' => (int) $mixed->lines[2]->id, 'qty' => '', 'selected' => false],
        ], $this->newRequestId());
        $this->assertSucceeded($this->post($this->startStoreUrl($mixed), $mixedBody), $mixed, $mixedBefore);

        $partial = $this->makeOrder(
            PurchaseOrderType::GREIGE,
            PurchaseOrderStatus::PARTIAL,
            [['qty_tan' => '10.00', 'received_qty_tan' => '2.00']],
        );
        $this->addRecipesWithEnoughStock($partial);
        $partialBefore = $this->dataSnapshot();
        $this->assertSucceeded(
            $this->post($this->startStoreUrl($partial), $this->selectedLineBody($partial, '1.00', $this->newRequestId())),
            $partial,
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
        $this->addRecipesWithEnoughStock($six);
        $sixBefore = $this->dataSnapshot();
        $sixRows = [];
        foreach ($six->lines as $line) {
            $sixRows[] = ['id' => (int) $line->id, 'qty' => '0.25', 'selected' => true];
        }
        $this->assertSucceeded(
            $this->post($this->startStoreUrl($six), $this->startPostBody($sixRows, $this->newRequestId())),
            $six,
            $sixBefore,
        );
    }

    /**
     * S2-03-14: 入力不備から同じ印でやり直せる。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_keeps_request_id_and_input_after_validation_error(): void
    {
        $order = $this->makeGreigeOrder();
        $this->addRecipesWithEnoughStock($order);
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
        $this->assertSucceeded($this->post($this->startStoreUrl($order), $retry), $order, $before);
    }

    /**
     * S2-04-03: 必要量が出せなければ D で止める。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_stops_as_d_when_required_kg_cannot_be_calculated(): void
    {
        $missingRecipe = $this->makeOrder(PurchaseOrderType::GREIGE, PurchaseOrderStatus::ORDERED, [
            ['qty_tan' => '10.00'],
            ['qty_tan' => '10.00'],
        ]);
        $this->addRecipeWithEmptyStock($missingRecipe->lines[1]->greige);
        $missingRecipeBefore = $this->dataSnapshot();
        $missingRecipeBody = $this->startPostBody([
            ['id' => (int) $missingRecipe->lines[0]->id, 'qty' => '1.00', 'selected' => true],
            ['id' => (int) $missingRecipe->lines[1]->id, 'qty' => '1.00', 'selected' => true],
        ], self::REQUEST_ID_P);
        $this->assertStoppedAsD(
            $this->post($this->startStoreUrl($missingRecipe), $missingRecipeBody),
            $missingRecipeBefore,
            '1.00',
            '1.00',
        );

        $missingLength = $this->makeOrder(PurchaseOrderType::GREIGE, PurchaseOrderStatus::ORDERED, [
            ['qty_tan' => '10.00'],
            ['qty_tan' => '10.00'],
        ]);
        $this->addRecipeWithEmptyStock($missingLength->lines[0]->greige);
        $this->addRecipeWithEmptyStock($missingLength->lines[1]->greige);
        $missingLength->lines[0]->meters_per_tan = null;
        $missingLength->lines[0]->save();
        $missingLengthBefore = $this->dataSnapshot();
        $missingLengthBody = $this->startPostBody([
            ['id' => (int) $missingLength->lines[0]->id, 'qty' => '1.00', 'selected' => true],
            ['id' => (int) $missingLength->lines[1]->id, 'qty' => '1.00', 'selected' => true],
        ], self::REQUEST_ID_P);
        $this->assertStoppedAsD(
            $this->post($this->startStoreUrl($missingLength), $missingLengthBody),
            $missingLengthBefore,
            '1.00',
            '1.00',
        );

        $missingMaterial = $this->makeOrder(PurchaseOrderType::GREIGE, PurchaseOrderStatus::ORDERED, [
            ['qty_tan' => '10.00'],
            ['qty_tan' => '10.00'],
        ]);
        $yarnA = Material::query()->create([
            'sku' => 'Y-S2-'.bin2hex(random_bytes(3)),
            'type' => Material::TYPE_YARN,
            'name' => 'テスト糸',
            'unit' => 'kg',
        ]);
        $recipeA = GreigeRecipe::query()->create([
            'greige_id' => $missingMaterial->lines[0]->greige->id,
            'loss_rate' => 0.03,
            'weaving_cost' => 100,
        ]);
        $recipeLineA = GreigeRecipeLine::query()->create([
            'greige_recipe_id' => $recipeA->id,
            'material_id' => $yarnA->id,
            'qty_per_m' => 0.2000,
        ]);
        $this->addRecipeWithEmptyStock($missingMaterial->lines[1]->greige);

        $hiddenLineIds = [(int) $recipeLineA->id];
        GreigeRecipeLine::retrieved(function (GreigeRecipeLine $line) use (&$hiddenLineIds): void {
            if (in_array((int) $line->id, $hiddenLineIds, true)) {
                $line->setRelation('material', null);
            }
        });

        $result = (new GreigeProductionStartRegistrar)->yarnRequirementsForLines([
            [
                'purchase_order_line_id' => (int) $missingMaterial->lines[0]->id,
                'qty_tan' => '1.00',
            ],
            [
                'purchase_order_line_id' => (int) $missingMaterial->lines[1]->id,
                'qty_tan' => '1.00',
            ],
        ]);
        $hiddenLineIds = [];

        $this->assertSame('D', $result['kind']);
        $this->assertSame([], $result['required_kg_by_material_id']);
        $this->assertSame([], $result['unrounded_kg_by_greige_sku_and_material_sku']);
        $this->assertNotNull(Material::query()->find($yarnA->id));
        $this->assertSame((int) $yarnA->id, (int) $recipeLineA->fresh()->material_id);
    }

    /**
     * S2-04-10: 丸め後 0.000kg は D。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_stops_as_d_when_rounded_required_kg_is_zero(): void
    {
        $order = $this->makeOrder(PurchaseOrderType::GREIGE, PurchaseOrderStatus::ORDERED, [
            ['qty_tan' => '10.00'],
            ['qty_tan' => '10.00'],
        ]);
        $lineA = $order->lines[0];
        $lineB = $order->lines[1];
        $lineA->meters_per_tan = 16;
        $lineA->save();

        $yarnA = Material::query()->create([
            'sku' => 'Y-S2-'.bin2hex(random_bytes(3)),
            'type' => Material::TYPE_YARN,
            'name' => 'テスト糸',
            'unit' => 'kg',
        ]);
        $recipeA = GreigeRecipe::query()->create([
            'greige_id' => $lineA->greige->id,
            'loss_rate' => 0,
            'weaving_cost' => 100,
        ]);
        GreigeRecipeLine::query()->create([
            'greige_recipe_id' => $recipeA->id,
            'material_id' => $yarnA->id,
            'qty_per_m' => 0.0001,
        ]);
        $this->addRecipeWithEmptyStock($lineB->greige);

        $before = $this->dataSnapshot();
        $body = $this->startPostBody([
            ['id' => (int) $lineA->id, 'qty' => '0.25', 'selected' => true],
            ['id' => (int) $lineB->id, 'qty' => '1.00', 'selected' => true],
        ], self::REQUEST_ID_P);

        $this->assertStoppedAsD(
            $this->post($this->startStoreUrl($order), $body),
            $before,
            '0.25',
            '1.00',
        );
    }

    /**
     * S2-04-04: 合算・丸め後の必要量を実在庫と比較する。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_compares_rounded_sum_to_effective_stock(): void
    {
        foreach ([1.002, 1.001] as $yarnXStock) {
            $prepared = $this->makeSum1001KgOrder($yarnXStock);
            $order = $prepared['order'];
            $before = $this->dataSnapshot();
            $this->assertSucceeded(
                $this->post($this->startStoreUrl($order), $this->sum1001SelectedBody($order, $this->newRequestId())),
                $order,
                $before,
            );
        }

        $short = $this->makeSum1001KgOrder(1.000);
        $order = $short['order'];
        $before = $this->dataSnapshot();
        $html = $this->assertStoppedAsB(
            $this->post($this->startStoreUrl($order), $this->sum1001SelectedBody($order)),
            $before,
        );
        $this->assertStringContainsString('value="'.self::REQUEST_ID_P.'"', $html);
        $this->assertStringContainsString('value="0.25"', $html);
        $this->assertStringContainsString('value="1.00"', $html);
        $this->assertMatchesRegularExpression('/name="lines\[0\]\[selected\]"[^>]*checked/', $html);
        $this->assertMatchesRegularExpression('/name="lines\[1\]\[selected\]"[^>]*checked/', $html);
        $this->assertDoesNotMatchRegularExpression('/name="lines\[2\]\[selected\]"[^>]*checked/', $html);
    }

    /**
     * S2-04-05: 未入荷の発注残や引当を判定に使わない。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_ignores_on_order_remaining_and_allocations(): void
    {
        $caseA = $this->makeLength40PartialStart(self::REQUEST_ID_P);
        $this->addStock($caseA['yarn'], 4.000);
        $yarnPo = $this->makeOrder(PurchaseOrderType::YARN, PurchaseOrderStatus::ORDERED, [
            ['qty_tan' => '10.00'],
        ]);
        $yarnPo->lines[0]->update([
            'material_id' => $caseA['yarn']->id,
            'qty_kg' => 10.000,
            'received_qty_kg' => 0,
        ]);
        YarnAllocation::query()->create([
            'purchase_order_id' => $caseA['order']->id,
            'material_id' => $caseA['yarn']->id,
            'qty_kg' => 5.000,
        ]);
        $beforeA = $this->dataSnapshot();
        $this->assertStoppedAsB(
            $this->post(
                $this->startStoreUrl($caseA['order']),
                $this->selectedLineBody($caseA['order'], '0.50', $this->newRequestId()),
            ),
            $beforeA,
        );

        $caseB = $this->makeLength40PartialStart(self::REQUEST_ID_Q);
        $this->addStock($caseB['yarn'], 5.000);
        YarnAllocation::query()->create([
            'purchase_order_id' => $caseB['order']->id,
            'material_id' => $caseB['yarn']->id,
            'qty_kg' => 1.000,
        ]);
        $beforeB = $this->dataSnapshot();
        $stampB = $this->newRequestId();
        $responseB = $this->post(
            $this->startStoreUrl($caseB['order']),
            $this->selectedLineBody($caseB['order'], '0.50', $stampB),
        );
        $responseB->assertOk();
        $htmlB = $responseB->getContent();
        $this->assertStringContainsString(self::D_HEADER, $htmlB);
        $this->assertStringNotContainsString(self::A_HEADER, $htmlB);
        $this->assertStringNotContainsString(self::B_MESSAGE, $htmlB);
        $this->assertStringNotContainsString('field-error', $htmlB);
        $this->assertNoYarnBreakdown($htmlB);
        $this->assertStringContainsString('value="'.$stampB.'"', $htmlB);
        $this->assertStringContainsString('value="0.50"', $htmlB);
        $this->assertMatchesRegularExpression('/name="lines\[0\]\[selected\]"[^>]*checked/', $htmlB);
        $this->assertSame($beforeB, $this->dataSnapshot());

        $caseC = $this->makeLength40PartialStart(self::REQUEST_ID_R);
        $this->addStock($caseC['yarn'], 5.000);
        $other = $this->makeGreigeOrder();
        YarnAllocation::query()->create([
            'purchase_order_id' => $other->id,
            'material_id' => $caseC['yarn']->id,
            'qty_kg' => 4.000,
        ]);
        YarnAllocation::query()->create([
            'purchase_order_id' => $caseC['order']->id,
            'material_id' => $caseC['yarn']->id,
            'qty_kg' => 5.000,
        ]);
        $beforeC = $this->dataSnapshot();
        $this->assertSucceeded(
            $this->post(
                $this->startStoreUrl($caseC['order']),
                $this->selectedLineBody($caseC['order'], '0.50', $this->newRequestId()),
            ),
            $caseC['order'],
            $beforeC,
        );
    }

    /**
     * S2-04-06: 登録時点の在庫で判断する。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_uses_stock_at_submit_time_not_screen_open(): void
    {
        $prepared = $this->makeLength40PartialStart();
        $order = $prepared['order'];
        $yarn = $prepared['yarn'];
        $this->addStock($yarn, 5.000);

        $screen = $this->get($this->startUrl($order))->assertOk();
        preg_match('/name="request_id" value="([^"]+)"/', $screen->getContent(), $matches);
        $requestId = $matches[1] ?? '';

        YarnStockMovement::query()->create([
            'material_id' => $yarn->id,
            'movement_type' => YarnMovementType::CONSUMPTION,
            'qty_kg' => -1.000,
            'reference_type' => YarnMovementReference::GREIGE_PRODUCTION_START,
            'reference_id' => 888888,
            'movement_date' => '2026-12-16',
            'note' => '別の開始の消費',
        ]);

        $before = $this->dataSnapshot();
        $html = $this->assertStoppedAsB(
            $this->post($this->startStoreUrl($order), $this->startPostBody([
                ['id' => (int) $order->lines[0]->id, 'qty' => '0.50', 'selected' => true],
            ], $requestId)),
            $before,
        );
        $this->assertStringContainsString('value="'.$requestId.'"', $html);
        $this->assertStringContainsString('value="0.50"', $html);
        $this->assertMatchesRegularExpression('/name="lines\[0\]\[selected\]"[^>]*checked/', $html);
        $this->assertStringNotContainsString('競合', $html);
    }

    /**
     * S2-04-07: 不足理由と品番ごとの内訳を表示する。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_shows_shortage_reason_and_per_sku_breakdown(): void
    {
        $order = $this->makeOrder(PurchaseOrderType::GREIGE, PurchaseOrderStatus::ORDERED, [
            ['qty_tan' => '10.00'],
            ['qty_tan' => '10.00'],
        ]);
        $lineA = $order->lines[0];
        $lineB = $order->lines[1];
        $lineA->meters_per_tan = 100;
        $lineA->save();
        $lineB->meters_per_tan = 80;
        $lineB->save();

        $yarnX = Material::query()->create([
            'sku' => 'Y-001',
            'type' => Material::TYPE_YARN,
            'name' => 'テスト糸X',
            'unit' => 'kg',
        ]);
        $yarnY = Material::query()->create([
            'sku' => 'Y-002',
            'type' => Material::TYPE_YARN,
            'name' => 'テスト糸Y',
            'unit' => 'kg',
        ]);
        $yarnZ = Material::query()->create([
            'sku' => 'Y-003',
            'type' => Material::TYPE_YARN,
            'name' => 'テスト糸Z',
            'unit' => 'kg',
        ]);
        $this->attachRecipe($lineA->greige, 0.2500, [
            ['material' => $yarnX, 'qty_per_m' => 0.1600],
            ['material' => $yarnY, 'qty_per_m' => 0.0640],
            ['material' => $yarnZ, 'qty_per_m' => 0.0100],
        ]);
        $this->attachRecipe($lineB->greige, 0.2500, [
            ['material' => $yarnX, 'qty_per_m' => 0.1600],
            ['material' => $yarnY, 'qty_per_m' => 0.1200],
            ['material' => $yarnZ, 'qty_per_m' => 0.0100],
        ]);
        $this->addStock($yarnX, 25.000);
        $this->addStock($yarnY, 15.000);
        $this->addStock($yarnZ, 100.000);
        $yarnPo = $this->makeOrder(PurchaseOrderType::YARN, PurchaseOrderStatus::ORDERED, [
            ['qty_tan' => '10.00'],
        ]);
        $yarnPo->lines[0]->update([
            'material_id' => $yarnX->id,
            'qty_kg' => 100.000,
            'received_qty_kg' => 0,
        ]);

        $order = $order->fresh(['lines.greige']);
        $skuA = (string) $order->lines[0]->greige->sku;
        $skuB = (string) $order->lines[1]->greige->sku;
        $before = $this->dataSnapshot();
        $html = $this->assertStoppedAsB(
            $this->post($this->startStoreUrl($order), $this->startPostBody([
                ['id' => (int) $order->lines[0]->id, 'qty' => '1.00', 'selected' => true],
                ['id' => (int) $order->lines[1]->id, 'qty' => '0.75', 'selected' => true],
            ], self::REQUEST_ID_P)),
            $before,
        );

        $this->assertStringContainsString('Y-001', $html);
        $this->assertStringContainsString('32kg', $html);
        $this->assertStringContainsString('25kg', $html);
        $this->assertStringContainsString('7kg', $html);
        $this->assertStringContainsString('Y-002', $html);
        $this->assertStringContainsString('17kg', $html);
        $this->assertStringContainsString('15kg', $html);
        $this->assertStringContainsString('2kg', $html);
        $this->assertStringContainsString($skuA, $html);
        $this->assertStringContainsString('20 kg', $html);
        $this->assertStringContainsString('12 kg', $html);
        $this->assertStringContainsString($skuB, $html);
        $this->assertStringContainsString('8 kg', $html);
        $this->assertStringContainsString('9 kg', $html);
        $this->assertStringNotContainsString('Y-003', $html);
        $this->assertStringContainsString('必要糸量はロス込み。発注残の糸は実在庫に含めません。', $html);
        $this->assertStringContainsString('開始数量を修正して再登録してください。', $html);
        $this->assertStringContainsString('value="1.00"', $html);
        $this->assertStringContainsString('value="0.75"', $html);
        $this->assertStringContainsString('value="'.self::REQUEST_ID_P.'"', $html);
    }

    /**
     * S2-04-08: 利用者が数量を直して再送できる。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_allows_qty_correction_and_resubmit_with_same_request_id(): void
    {
        $prepared = $this->makeLength40PartialStart();
        $this->addStock($prepared['yarn'], 2.500);
        $order = $prepared['order'];
        YarnAllocation::query()->create([
            'purchase_order_id' => $order->id,
            'material_id' => $prepared['yarn']->id,
            'qty_kg' => 2.500,
        ]);
        $requestId = $this->newRequestId();
        $before = $this->dataSnapshot();

        $firstHtml = $this->assertStoppedAsB(
            $this->post($this->startStoreUrl($order), $this->selectedLineBody($order, '0.50', $requestId)),
            $before,
        );
        $this->assertStringContainsString('value="0.50"', $firstHtml);
        $this->assertStringNotContainsString('value="0.25"', $firstHtml);
        $this->assertStringContainsString('value="'.$requestId.'"', $firstHtml);
        $this->assertMatchesRegularExpression('/name="lines\[0\]\[selected\]"[^>]*checked/', $firstHtml);

        $this->assertSucceeded(
            $this->post($this->startStoreUrl($order), $this->startPostBody([
                ['id' => (int) $order->lines[0]->id, 'qty' => '0.25', 'selected' => true],
            ], $requestId)),
            $order,
            $before,
        );
    }

    /**
     * S2-04-09: 判定に使った必要量をそのまま渡す。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_passes_the_same_required_kg_used_for_the_check(): void
    {
        $prepared = $this->makeSum1001KgOrder(1.002);
        $order = $prepared['order'];
        $yarnX = $prepared['yarnX'];
        $yarnY = $prepared['yarnY'];
        $before = $this->dataSnapshot();

        $this->assertSucceeded(
            $this->post($this->startStoreUrl($order), $this->sum1001SelectedBody($order, $this->newRequestId())),
            $order,
            $before,
        );

        $selected = [
            [
                'purchase_order_line_id' => (int) $order->lines[0]->id,
                'qty_tan' => '0.25',
            ],
            [
                'purchase_order_line_id' => (int) $order->lines[1]->id,
                'qty_tan' => '0.25',
            ],
        ];
        $calculated = (new GreigeProductionStartRegistrar)->yarnRequirementsForLines($selected);
        $this->assertEqualsWithDelta(1.001, $calculated['required_kg_by_material_id'][$yarnX->id], 0.0001);
        $this->assertEqualsWithDelta(0.801, $calculated['required_kg_by_material_id'][$yarnY->id], 0.0001);
        $this->assertCount(2, $calculated['required_kg_by_material_id']);
    }

    /**
     * S2-05-01: 登録1回と選んだ明細の実績を残す。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_records_start_header_and_selected_line_qtys(): void
    {
        $this->freezeRegistrationTime();

        $single = $this->makeOneLineNeeded5Kg();
        $order1 = $single['order'];
        $before1 = $this->dataSnapshot();
        $this->assertSucceeded(
            $this->post($this->startStoreUrl($order1), $this->selectedLineBody($order1, '0.50', self::REQUEST_ID_P)),
            $order1,
            $before1,
        );

        $starts1 = GreigeProductionStart::query()->where('purchase_order_id', $order1->id)->get();
        $this->assertCount(1, $starts1);
        $this->assertSame(self::REQUEST_ID_P, $starts1[0]->request_id);
        $this->assertSame('2026-12-16 14:00:00', $starts1[0]->created_at->format('Y-m-d H:i:s'));
        $lines1 = GreigeProductionStartLine::query()
            ->where('greige_production_start_id', $starts1[0]->id)
            ->get();
        $this->assertCount(1, $lines1);
        $this->assertSame((int) $order1->lines[0]->id, (int) $lines1[0]->purchase_order_line_id);
        $this->assertSame('0.50', (string) $lines1[0]->qty_tan);
        $this->assertSame('2026-12-16 14:00:00', $lines1[0]->created_at->format('Y-m-d H:i:s'));

        $sum = $this->makeSum1001KgOrder(1.002);
        $order2 = $sum['order'];
        $before2 = $this->dataSnapshot();
        $this->assertSucceeded(
            $this->post($this->startStoreUrl($order2), $this->sum1001SelectedBody($order2, self::REQUEST_ID_Q)),
            $order2,
            $before2,
        );

        $starts2 = GreigeProductionStart::query()->where('purchase_order_id', $order2->id)->get();
        $this->assertCount(1, $starts2);
        $this->assertSame(self::REQUEST_ID_Q, $starts2[0]->request_id);
        $this->assertSame('2026-12-16 14:00:00', $starts2[0]->created_at->format('Y-m-d H:i:s'));
        $lines2 = GreigeProductionStartLine::query()
            ->where('greige_production_start_id', $starts2[0]->id)
            ->orderBy('purchase_order_line_id')
            ->get();
        $this->assertCount(2, $lines2);
        $this->assertSame((int) $order2->lines[0]->id, (int) $lines2[0]->purchase_order_line_id);
        $this->assertSame('0.25', (string) $lines2[0]->qty_tan);
        $this->assertSame((int) $order2->lines[1]->id, (int) $lines2[1]->purchase_order_line_id);
        $this->assertSame('0.25', (string) $lines2[1]->qty_tan);
        $this->assertSame('2026-12-16 14:00:00', $lines2[0]->created_at->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-16 14:00:00', $lines2[1]->created_at->format('Y-m-d H:i:s'));
        $this->assertSame(0, GreigeProductionStartLine::query()
            ->where('purchase_order_line_id', $order2->lines[2]->id)
            ->count());
    }

    /**
     * S2-05-02: 確認済みの必要量で糸を消費する。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_consumes_yarn_by_confirmed_required_kg(): void
    {
        $this->freezeRegistrationTime();
        $prepared = $this->makeSum1001KgOrder(1.002);
        $order = $prepared['order'];
        $yarnX = $prepared['yarnX'];
        $yarnY = $prepared['yarnY'];
        $stockXBefore = YarnInventory::effectiveStockKg((int) $yarnX->id);
        $stockYBefore = YarnInventory::effectiveStockKg((int) $yarnY->id);
        $existingMovementIds = YarnStockMovement::query()->orderBy('id')->pluck('id')->all();
        $existingMovementQtys = YarnStockMovement::query()->orderBy('id')->pluck('qty_kg', 'id')->all();
        $before = $this->dataSnapshot();

        $selected = [
            [
                'purchase_order_line_id' => (int) $order->lines[0]->id,
                'qty_tan' => '0.25',
            ],
            [
                'purchase_order_line_id' => (int) $order->lines[1]->id,
                'qty_tan' => '0.25',
            ],
        ];
        $calculated = (new GreigeProductionStartRegistrar)->yarnRequirementsForLines($selected);

        $this->assertSucceeded(
            $this->post($this->startStoreUrl($order), $this->sum1001SelectedBody($order, self::REQUEST_ID_P)),
            $order,
            $before,
        );

        $start = GreigeProductionStart::query()
            ->where('purchase_order_id', $order->id)
            ->where('request_id', self::REQUEST_ID_P)
            ->firstOrFail();
        $consumptions = YarnStockMovement::query()
            ->where('movement_type', YarnMovementType::CONSUMPTION)
            ->where('reference_type', YarnMovementReference::GREIGE_PRODUCTION_START)
            ->where('reference_id', $start->id)
            ->get();
        $this->assertCount(2, $consumptions);
        $byMaterial = [];
        foreach ($consumptions as $row) {
            $byMaterial[(int) $row->material_id] = $row;
        }
        $this->assertArrayHasKey((int) $yarnX->id, $byMaterial);
        $this->assertArrayHasKey((int) $yarnY->id, $byMaterial);
        $this->assertEqualsWithDelta(
            -1 * $calculated['required_kg_by_material_id'][$yarnX->id],
            (float) $byMaterial[(int) $yarnX->id]->qty_kg,
            0.0001,
        );
        $this->assertEqualsWithDelta(-1.001, (float) $byMaterial[(int) $yarnX->id]->qty_kg, 0.0001);
        $this->assertEqualsWithDelta(-0.801, (float) $byMaterial[(int) $yarnY->id]->qty_kg, 0.0001);
        $this->assertSame('2026-12-16', $byMaterial[(int) $yarnX->id]->movement_date->toDateString());
        $this->assertSame('2026-12-16', $byMaterial[(int) $yarnY->id]->movement_date->toDateString());
        $this->assertEqualsWithDelta(1.001, $stockXBefore - YarnInventory::effectiveStockKg((int) $yarnX->id), 0.0001);
        $this->assertEqualsWithDelta(0.801, $stockYBefore - YarnInventory::effectiveStockKg((int) $yarnY->id), 0.0001);
        $this->assertSame(0, GreigeProductionStartLine::query()
            ->where('purchase_order_line_id', $order->lines[2]->id)
            ->count());
        foreach ($existingMovementIds as $movementId) {
            $fresh = YarnStockMovement::query()->findOrFail($movementId);
            $this->assertEqualsWithDelta((float) $existingMovementQtys[$movementId], (float) $fresh->qty_kg, 0.0001);
        }
    }

    /**
     * S2-05-03: 対象の引当だけを消費と同じ量減らす。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_decreases_only_target_allocations_by_consumed_kg(): void
    {
        $orderA = $this->makeGreigeOrder();
        $yarnXa = $this->createYarn('Y-X-');
        YarnAllocation::query()->create([
            'purchase_order_id' => $orderA->id,
            'material_id' => $yarnXa->id,
            'qty_kg' => 2.000,
        ]);
        YarnAllocation::decreaseForProductionStart((int) $orderA->id, [(int) $yarnXa->id => 1.001]);
        $remainingA = YarnAllocation::query()
            ->where('purchase_order_id', $orderA->id)
            ->where('material_id', $yarnXa->id)
            ->first();
        $this->assertNotNull($remainingA);
        $this->assertEqualsWithDelta(0.999, (float) $remainingA->qty_kg, 0.0001);

        $orderB = $this->makeGreigeOrder();
        $yarnYb = $this->createYarn('Y-Y-');
        YarnAllocation::query()->create([
            'purchase_order_id' => $orderB->id,
            'material_id' => $yarnYb->id,
            'qty_kg' => 0.801,
        ]);
        YarnAllocation::decreaseForProductionStart((int) $orderB->id, [(int) $yarnYb->id => 0.801]);
        $this->assertNull(
            YarnAllocation::query()
                ->where('purchase_order_id', $orderB->id)
                ->where('material_id', $yarnYb->id)
                ->first(),
        );

        $orderC = $this->makeGreigeOrder();
        $yarnC = $this->createYarn();
        try {
            YarnAllocation::decreaseForProductionStart((int) $orderC->id, [(int) $yarnC->id => 1.000]);
            $this->fail('引当行が無いときは例外で止まる');
        } catch (InvalidArgumentException) {
        }
        $this->assertSame(0, YarnAllocation::query()->where('purchase_order_id', $orderC->id)->count());

        $orderD = $this->makeGreigeOrder();
        $yarnXd = $this->createYarn('Y-X-');
        YarnAllocation::query()->create([
            'purchase_order_id' => $orderD->id,
            'material_id' => $yarnXd->id,
            'qty_kg' => 1.000,
        ]);
        try {
            YarnAllocation::decreaseForProductionStart((int) $orderD->id, [(int) $yarnXd->id => 5.000]);
            $this->fail('引当が足りないときは例外で止まる');
        } catch (InvalidArgumentException) {
        }
        $unchangedD = YarnAllocation::query()
            ->where('purchase_order_id', $orderD->id)
            ->where('material_id', $yarnXd->id)
            ->firstOrFail();
        $this->assertEqualsWithDelta(1.000, (float) $unchangedD->qty_kg, 0.0001);

        $prepared = $this->makeSum1001KgOrder(1.002);
        $orderE = $prepared['order'];
        $yarnX = $prepared['yarnX'];
        $yarnY = $prepared['yarnY'];
        YarnAllocation::query()
            ->where('purchase_order_id', $orderE->id)
            ->where('material_id', $yarnY->id)
            ->update(['qty_kg' => 0.801]);
        $yarnZ = $this->createYarn('Y-Z-');
        $this->addStock($yarnZ, 1.000);
        $allocationZ = YarnAllocation::query()->create([
            'purchase_order_id' => $orderE->id,
            'material_id' => $yarnZ->id,
            'qty_kg' => 1.000,
        ]);
        $other = $this->makeGreigeOrder();
        $allocationOther = YarnAllocation::query()->create([
            'purchase_order_id' => $other->id,
            'material_id' => $yarnX->id,
            'qty_kg' => 3.000,
        ]);
        $allocationX = YarnAllocation::query()
            ->where('purchase_order_id', $orderE->id)
            ->where('material_id', $yarnX->id)
            ->firstOrFail();
        $allocationXId = (int) $allocationX->id;
        $stockXBefore = YarnInventory::effectiveStockKg((int) $yarnX->id);
        $stockYBefore = YarnInventory::effectiveStockKg((int) $yarnY->id);
        $stockZBefore = YarnInventory::effectiveStockKg((int) $yarnZ->id);
        $beforeE = $this->dataSnapshot();

        $this->assertSucceeded(
            $this->post($this->startStoreUrl($orderE), $this->sum1001SelectedBody($orderE, self::REQUEST_ID_P)),
            $orderE,
            $beforeE,
        );

        $freshX = YarnAllocation::query()->find($allocationXId);
        $this->assertNotNull($freshX);
        $this->assertEqualsWithDelta(0.999, (float) $freshX->qty_kg, 0.0001);
        $this->assertNull(
            YarnAllocation::query()
                ->where('purchase_order_id', $orderE->id)
                ->where('material_id', $yarnY->id)
                ->first(),
        );
        $freshZ = YarnAllocation::query()->find((int) $allocationZ->id);
        $this->assertNotNull($freshZ);
        $this->assertEqualsWithDelta(1.000, (float) $freshZ->qty_kg, 0.0001);
        $freshOther = YarnAllocation::query()->find((int) $allocationOther->id);
        $this->assertNotNull($freshOther);
        $this->assertEqualsWithDelta(3.000, (float) $freshOther->qty_kg, 0.0001);
        $this->assertEqualsWithDelta(1.001, $stockXBefore - YarnInventory::effectiveStockKg((int) $yarnX->id), 0.0001);
        $this->assertEqualsWithDelta(0.801, $stockYBefore - YarnInventory::effectiveStockKg((int) $yarnY->id), 0.0001);
        $this->assertEqualsWithDelta($stockZBefore, YarnInventory::effectiveStockKg((int) $yarnZ->id), 0.0001);
    }

    /**
     * S2-05-04: 分割開始では今回分だけ追加する。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_split_start_adds_only_this_attempt(): void
    {
        $this->freezeRegistrationTime();
        $prepared = $this->makeSplitAdditionalOrder();
        $order = $prepared['order'];
        $yarnX = $prepared['yarnX'];
        $pastStart = $prepared['pastStart'];
        $pastLine = GreigeProductionStartLine::query()
            ->where('greige_production_start_id', $pastStart->id)
            ->firstOrFail();
        $pastLineId = (int) $pastLine->id;
        $pastMovement = YarnStockMovement::query()
            ->where('reference_type', YarnMovementReference::GREIGE_PRODUCTION_START)
            ->where('reference_id', $pastStart->id)
            ->firstOrFail();
        $pastMovementId = (int) $pastMovement->id;
        $receivingId = (int) $prepared['receiving']->id;
        $receivingLineId = (int) $prepared['receivingLine']->id;
        $receivingLineQty = (string) $prepared['receivingLine']->qty_tan;
        $before = $this->dataSnapshot();

        $this->get($this->startUrl($order))->assertOk();
        $this->assertSucceeded(
            $this->post($this->startStoreUrl($order), $this->startPostBody([
                ['id' => (int) $order->lines[0]->id, 'qty' => '3.00', 'selected' => true],
                ['id' => (int) $order->lines[1]->id, 'qty' => '1.00', 'selected' => false],
                ['id' => (int) $order->lines[2]->id, 'qty' => '', 'selected' => false],
            ], self::REQUEST_ID_Q)),
            $order,
            $before,
        );

        $starts = GreigeProductionStart::query()
            ->where('purchase_order_id', $order->id)
            ->orderBy('id')
            ->get();
        $this->assertCount(2, $starts);
        $this->assertSame(self::REQUEST_ID_P, $starts[0]->request_id);
        $this->assertSame(self::REQUEST_ID_Q, $starts[1]->request_id);
        $freshPastLine = GreigeProductionStartLine::query()->findOrFail($pastLineId);
        $this->assertSame('3.00', (string) $freshPastLine->qty_tan);
        $linesA = GreigeProductionStartLine::query()
            ->where('purchase_order_line_id', $order->lines[0]->id)
            ->orderBy('id')
            ->get();
        $this->assertCount(2, $linesA);
        $this->assertSame('3.00', (string) $linesA[0]->qty_tan);
        $this->assertSame('3.00', (string) $linesA[1]->qty_tan);
        $this->assertEqualsWithDelta(6.00, (float) $linesA[0]->qty_tan + (float) $linesA[1]->qty_tan, 0.0001);
        $this->assertSame(0, GreigeProductionStartLine::query()
            ->whereIn('purchase_order_line_id', [(int) $order->lines[1]->id, (int) $order->lines[2]->id])
            ->count());

        $freshPastMovement = YarnStockMovement::query()->findOrFail($pastMovementId);
        $this->assertEqualsWithDelta(-30.000, (float) $freshPastMovement->qty_kg, 0.0001);
        $newStart = GreigeProductionStart::query()
            ->where('request_id', self::REQUEST_ID_Q)
            ->firstOrFail();
        $newConsumption = YarnStockMovement::query()
            ->where('reference_type', YarnMovementReference::GREIGE_PRODUCTION_START)
            ->where('reference_id', $newStart->id)
            ->firstOrFail();
        $this->assertEqualsWithDelta(-30.000, (float) $newConsumption->qty_kg, 0.0001);
        $this->assertEqualsWithDelta(20.000, YarnInventory::effectiveStockKg((int) $yarnX->id), 0.0001);
        $allocation = YarnAllocation::query()
            ->where('purchase_order_id', $order->id)
            ->where('material_id', $yarnX->id)
            ->firstOrFail();
        $this->assertEqualsWithDelta(10.000, (float) $allocation->qty_kg, 0.0001);

        $freshLine = $order->lines[0]->fresh();
        $this->assertSame('10.00', (string) $freshLine->qty_tan);
        $this->assertSame('2.00', (string) $freshLine->received_qty_tan);
        $this->assertNotNull(Receiving::query()->find($receivingId));
        $freshReceivingLine = ReceivingLine::query()->findOrFail($receivingLineId);
        $this->assertSame($receivingLineQty, (string) $freshReceivingLine->qty_tan);
        $this->assertSame('2.00', (string) $freshReceivingLine->qty_tan);
    }

    /**
     * S2-05-05: 成功を発注詳細で伝える。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_reports_success_on_purchase_show(): void
    {
        $prepared = $this->makeOneLineNeeded5Kg();
        $order = $prepared['order'];
        $response = $this->post(
            $this->startStoreUrl($order),
            $this->selectedLineBody($order, '0.50', self::REQUEST_ID_P),
        );
        $response->assertRedirect(route('purchases.show', $order->id));
        $response->assertSessionHas('success', self::SUCCESS_MESSAGE);

        $detail = $this->get(route('purchases.show', $order->id));
        $detail->assertOk();
        $html = $detail->getContent();
        $this->assertStringContainsString(self::SUCCESS_MESSAGE, $html);
        $this->assertStringNotContainsString(self::A_HEADER, $html);
        $this->assertStringNotContainsString(self::B_MESSAGE, $html);
        $this->assertStringNotContainsString(self::D_MESSAGE, $html);
    }

    /**
     * S2-05-06: 引当がない・足りないときはDで止める。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_stops_as_d_when_allocation_is_missing_or_short(): void
    {
        $caseA = $this->makeLength40PartialStart($this->newRequestId());
        $this->addStock($caseA['yarn'], 5.000);
        $beforeA = $this->dataSnapshot();
        $existingStartA = GreigeProductionStart::query()
            ->where('purchase_order_id', $caseA['order']->id)
            ->firstOrFail();
        $existingLineA = GreigeProductionStartLine::query()
            ->where('greige_production_start_id', $existingStartA->id)
            ->firstOrFail();
        $existingLineAId = (int) $existingLineA->id;
        $responseA = $this->post(
            $this->startStoreUrl($caseA['order']),
            $this->selectedLineBody($caseA['order'], '0.50', self::REQUEST_ID_P),
        );
        $responseA->assertOk();
        $htmlA = $responseA->getContent();
        $this->assertStringContainsString(self::D_HEADER, $htmlA);
        $this->assertStringNotContainsString(self::A_HEADER, $htmlA);
        $this->assertStringNotContainsString(self::B_MESSAGE, $htmlA);
        $this->assertStringNotContainsString('field-error', $htmlA);
        $this->assertNoYarnBreakdown($htmlA);
        $this->assertStringContainsString('value="'.self::REQUEST_ID_P.'"', $htmlA);
        $this->assertStringContainsString('value="0.50"', $htmlA);
        $this->assertMatchesRegularExpression('/name="lines\[0\]\[selected\]"[^>]*checked/', $htmlA);
        $this->assertSame($beforeA, $this->dataSnapshot());
        $this->assertSame($existingLineAId, (int) GreigeProductionStartLine::query()->findOrFail($existingLineAId)->id);
        $this->assertSame('3.00', (string) GreigeProductionStartLine::query()->findOrFail($existingLineAId)->qty_tan);

        $caseB = $this->makeLength40PartialStart($this->newRequestId());
        $this->addStock($caseB['yarn'], 5.000);
        YarnAllocation::query()->create([
            'purchase_order_id' => $caseB['order']->id,
            'material_id' => $caseB['yarn']->id,
            'qty_kg' => 1.000,
        ]);
        $beforeB = $this->dataSnapshot();
        $existingStartB = GreigeProductionStart::query()
            ->where('purchase_order_id', $caseB['order']->id)
            ->firstOrFail();
        $existingLineB = GreigeProductionStartLine::query()
            ->where('greige_production_start_id', $existingStartB->id)
            ->firstOrFail();
        $existingLineBId = (int) $existingLineB->id;
        $responseB = $this->post(
            $this->startStoreUrl($caseB['order']),
            $this->selectedLineBody($caseB['order'], '0.50', self::REQUEST_ID_Q),
        );
        $responseB->assertOk();
        $htmlB = $responseB->getContent();
        $this->assertStringContainsString(self::D_HEADER, $htmlB);
        $this->assertStringNotContainsString(self::A_HEADER, $htmlB);
        $this->assertStringNotContainsString(self::B_MESSAGE, $htmlB);
        $this->assertStringNotContainsString('field-error', $htmlB);
        $this->assertNoYarnBreakdown($htmlB);
        $this->assertStringContainsString('value="'.self::REQUEST_ID_Q.'"', $htmlB);
        $this->assertStringContainsString('value="0.50"', $htmlB);
        $this->assertMatchesRegularExpression('/name="lines\[0\]\[selected\]"[^>]*checked/', $htmlB);
        $this->assertSame($beforeB, $this->dataSnapshot());
        $this->assertSame($existingLineBId, (int) GreigeProductionStartLine::query()->findOrFail($existingLineBId)->id);
        $this->assertSame('3.00', (string) GreigeProductionStartLine::query()->findOrFail($existingLineBId)->qty_tan);
    }

    /**
     * 1明細を選んだ正常な送信本文を返す。
     *
     * @param  PurchaseOrder  $order  明細が1件以上ある発注
     * @param  string  $qty  今回開始
     * @param  string  $requestId  印。省略時は印P
     * @return array<string, mixed> POST 本文
     */
    private function selectedLineBody(
        PurchaseOrder $order,
        string $qty,
        string $requestId = self::REQUEST_ID_P,
    ): array {
        return $this->startPostBody([
            ['id' => (int) $order->lines->first()->id, 'qty' => $qty, 'selected' => true],
        ], $requestId);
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
     * 成功であり、同じ発注の詳細へ戻り、データが増えることを確認する。
     *
     * @param  TestResponse  $response  POST の応答
     * @param  PurchaseOrder  $order  対象発注。詳細 URL の発注 ID に使う
     * @param  array<string, mixed>  $before  操作前の件数と値
     * @return void 合否は PHPUnit のアサーションで判定する
     */
    private function assertSucceeded(TestResponse $response, PurchaseOrder $order, array $before): void
    {
        $response->assertRedirect(route('purchases.show', $order->id));
        $response->assertSessionHas('success', self::SUCCESS_MESSAGE);
        $this->assertNotSame($before, $this->dataSnapshot());
    }

    /**
     * まだ使っていない印を返す。
     *
     * 同じテストで成功を複数回書くとき、印の重複禁止に当たらないようにする。
     *
     * @return string  UUID 文字列
     */
    private function newRequestId(): string
    {
        return (string) Str::uuid();
    }

    /**
     * ⑤で時刻固定と書いてあるときのサーバ時刻にする。
     *
     * created_at は 2026-12-16 14:00:00。消費日は BusinessDate::today() が見る日付。
     *
     * @return void 以降の now と登録日を固定する
     */
    private function freezeRegistrationTime(): void
    {
        config()->set('business.fixed_date', '2026-12-16');
        $this->travelTo('2026-12-16 14:00:00');
    }

    /**
     * S2-03-10 用。明細Aの開始可能が 5.00 反の生機発注を返す。
     *
     * @return PurchaseOrder  レシピと足りる実在庫・引当付きの発注
     */
    private function makeOrderWithLineARemainingFive(): PurchaseOrder
    {
        $order = $this->makeOrder(PurchaseOrderType::GREIGE, PurchaseOrderStatus::ORDERED, [
            ['qty_tan' => '10.00'],
            ['qty_tan' => '8.00'],
        ]);
        $this->addStartQty($order, $order->lines[0], '3.00', $this->newRequestId());
        $this->addStartQty($order, $order->lines[0], '2.00', $this->newRequestId());
        $this->addStartQty($order, $order->lines[1], '1.00', $this->newRequestId());
        $order = $order->fresh(['lines.greige']);
        $this->addRecipesWithEnoughStock($order);

        return $order;
    }

    /**
     * D であり、A／B にも赤枠にも糸の内訳にも保存にもしないことを確認する。
     *
     * @param  TestResponse  $response  POST の応答
     * @param  array<string, mixed>  $before  操作前の件数と値
     * @param  string  $qtyA  明細Aに残る今回開始
     * @param  string  $qtyB  明細Bに残る今回開始
     * @return void 合否は PHPUnit のアサーションで判定する
     */
    private function assertStoppedAsD(
        TestResponse $response,
        array $before,
        string $qtyA,
        string $qtyB,
    ): void {
        $response->assertOk();
        $html = $response->getContent();
        $this->assertStringContainsString(self::D_HEADER, $html);
        $this->assertStringNotContainsString(self::A_HEADER, $html);
        $this->assertStringNotContainsString(self::A_NONE, $html);
        $this->assertStringNotContainsString(self::B_MESSAGE, $html);
        $this->assertStringNotContainsString('field-error', $html);
        $this->assertNoYarnBreakdown($html);
        $this->assertStringContainsString('value="'.self::REQUEST_ID_P.'"', $html);
        $this->assertStringContainsString('value="'.$qtyA.'"', $html);
        $this->assertStringContainsString('value="'.$qtyB.'"', $html);
        $this->assertMatchesRegularExpression('/name="lines\[0\]\[selected\]"[^>]*checked/', $html);
        $this->assertMatchesRegularExpression('/name="lines\[1\]\[selected\]"[^>]*checked/', $html);
        $this->assertSame($before, $this->dataSnapshot());
    }

    /**
     * B であり、A／D にも赤枠にも保存にもしないことを確認する。
     *
     * @param  TestResponse  $response  POST の応答
     * @param  array<string, mixed>  $before  操作前の件数と値
     * @return string  画面の HTML。印や数量の残りの確認に使う
     */
    private function assertStoppedAsB(TestResponse $response, array $before): string
    {
        $response->assertOk();
        $html = $response->getContent();
        $this->assertStringContainsString(self::B_HEADER, $html);
        $this->assertStringNotContainsString(self::A_HEADER, $html);
        $this->assertStringNotContainsString(self::A_NONE, $html);
        $this->assertStringNotContainsString(self::D_MESSAGE, $html);
        $this->assertStringNotContainsString('field-error', $html);
        $this->assertSame($before, $this->dataSnapshot());

        return $html;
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
     * 合算1.001kg の3明細発注と、指定した糸Xの実在庫を返す。
     *
     * @param  float  $yarnXStockKg  糸Xの増減合計（kg）
     * @return array{order: PurchaseOrder, yarnX: Material, yarnY: Material}  明細A・B・Cと糸
     */
    private function makeSum1001KgOrder(float $yarnXStockKg): array
    {
        $order = $this->makeOrder(PurchaseOrderType::GREIGE, PurchaseOrderStatus::ORDERED, [
            ['qty_tan' => '10.00'],
            ['qty_tan' => '8.00'],
            ['qty_tan' => '5.00'],
        ]);
        foreach ($order->lines as $line) {
            $line->meters_per_tan = 40;
            $line->save();
        }

        $yarnX = $this->createYarn('Y-X-');
        $yarnY = $this->createYarn('Y-Y-');
        $this->attachRecipe($order->lines[0]->greige, 0.0008, [
            ['material' => $yarnX, 'qty_per_m' => 0.0500],
            ['material' => $yarnY, 'qty_per_m' => 0.0800],
        ]);
        $this->attachRecipe($order->lines[1]->greige, 0.0008, [
            ['material' => $yarnX, 'qty_per_m' => 0.0500],
        ]);
        $this->attachRecipe($order->lines[2]->greige, 0.0008, [
            ['material' => $yarnX, 'qty_per_m' => 0.0500],
        ]);
        $this->addStock($yarnX, $yarnXStockKg);
        $this->addStock($yarnY, 1.000);
        YarnAllocation::query()->create([
            'purchase_order_id' => $order->id,
            'material_id' => $yarnX->id,
            'qty_kg' => 2.000,
        ]);
        YarnAllocation::query()->create([
            'purchase_order_id' => $order->id,
            'material_id' => $yarnY->id,
            'qty_kg' => 2.000,
        ]);

        return [
            'order' => $order->fresh(['lines.greige']),
            'yarnX' => $yarnX,
            'yarnY' => $yarnY,
        ];
    }

    /**
     * 合算1.001kg で A・B を選び、C は数量だけ残す送信本文を返す。
     *
     * @param  PurchaseOrder  $order  明細3件の発注
     * @param  string  $requestId  印。省略時は印P
     * @return array<string, mixed> POST 本文
     */
    private function sum1001SelectedBody(PurchaseOrder $order, string $requestId = self::REQUEST_ID_P): array
    {
        return $this->startPostBody([
            ['id' => (int) $order->lines[0]->id, 'qty' => '0.25', 'selected' => true],
            ['id' => (int) $order->lines[1]->id, 'qty' => '0.25', 'selected' => true],
            ['id' => (int) $order->lines[2]->id, 'qty' => '1.00', 'selected' => false],
        ], $requestId);
    }

    /**
     * 長さ40の一部開始（必要量 5.000 kg）を返す。
     *
     * @param  string  $startRequestId  既存の開始実績の印。同じテストで複数作るときは別にする
     * @return array{order: PurchaseOrder, yarn: Material}  発注とレシピの糸
     */
    private function makeLength40PartialStart(string $startRequestId = self::REQUEST_ID_P): array
    {
        $order = $this->makeGreigeOrder();
        $line = $order->lines[0];
        $this->addStartQty($order, $line, '3.00', $startRequestId);
        $line->meters_per_tan = 40;
        $line->save();
        $line->greige->meters_per_tan = 100;
        $line->greige->save();

        $yarn = $this->createYarn();
        $this->attachRecipe($line->greige, 0.2500, [
            ['material' => $yarn, 'qty_per_m' => 0.2000],
        ]);

        return [
            'order' => $order->fresh(['lines.greige']),
            'yarn' => $yarn,
        ];
    }

    /**
     * ⑤の「1明細・必要5kg」を返す。開始実績は無い。
     *
     * @return array{order: PurchaseOrder, yarn: Material}  発注とレシピの糸
     */
    private function makeOneLineNeeded5Kg(): array
    {
        $order = $this->makeGreigeOrder();
        $line = $order->lines[0];
        $line->meters_per_tan = 40;
        $line->save();
        $line->greige->meters_per_tan = 100;
        $line->greige->save();

        $yarn = $this->createYarn();
        $this->attachRecipe($line->greige, 0.2500, [
            ['material' => $yarn, 'qty_per_m' => 0.2000],
        ]);
        $this->addStock($yarn, 10.000);
        YarnAllocation::query()->create([
            'purchase_order_id' => $order->id,
            'material_id' => $yarn->id,
            'qty_kg' => 10.000,
        ]);

        return [
            'order' => $order->fresh(['lines.greige']),
            'yarn' => $yarn,
        ];
    }

    /**
     * ⑤の「分割追加」を返す。印Pの開始・消費・入荷済みを含む。
     *
     * @return array{
     *     order: PurchaseOrder,
     *     yarnX: Material,
     *     pastStart: GreigeProductionStart,
     *     receiving: Receiving,
     *     receivingLine: ReceivingLine
     * }  発注と過去分
     */
    private function makeSplitAdditionalOrder(): array
    {
        $order = $this->makeOrder(PurchaseOrderType::GREIGE, PurchaseOrderStatus::ORDERED, [
            ['qty_tan' => '10.00', 'received_qty_tan' => '2.00'],
            ['qty_tan' => '8.00'],
            ['qty_tan' => '5.00'],
        ]);
        foreach ($order->lines as $line) {
            $line->meters_per_tan = 40;
            $line->save();
        }

        $yarnX = $this->createYarn('Y-X-');
        $this->attachRecipe($order->lines[0]->greige, 0.2500, [
            ['material' => $yarnX, 'qty_per_m' => 0.2000],
        ]);
        $this->addStartQty($order, $order->lines[0], '3.00', self::REQUEST_ID_P);
        $pastStart = GreigeProductionStart::query()
            ->where('purchase_order_id', $order->id)
            ->where('request_id', self::REQUEST_ID_P)
            ->firstOrFail();
        $this->addStock($yarnX, 80.000);
        YarnStockMovementRecorder::recordProductionStartConsumption(
            $pastStart,
            (int) $yarnX->id,
            30.000,
            '2026-12-01',
        );
        YarnAllocation::query()->create([
            'purchase_order_id' => $order->id,
            'material_id' => $yarnX->id,
            'qty_kg' => 40.000,
        ]);
        $receiving = Receiving::query()->create([
            'code' => 'RCV-S2-'.bin2hex(random_bytes(3)),
            'received_date' => '2026-12-01',
        ]);
        $receivingLine = ReceivingLine::query()->create([
            'receiving_id' => $receiving->id,
            'purchase_order_line_id' => $order->lines[0]->id,
            'line_no' => 1,
            'qty_tan' => '2.00',
            'qty_m' => 80,
            'qty_kg' => 0,
        ]);

        return [
            'order' => $order->fresh(['lines.greige']),
            'yarnX' => $yarnX,
            'pastStart' => $pastStart,
            'receiving' => $receiving,
            'receivingLine' => $receivingLine,
        ];
    }

    /**
     * テスト用の糸マスタを1件作る。
     *
     * @param  string  $skuPrefix  SKU の先頭。呼び出しごとに別の値を足す
     * @return Material  保存した糸
     */
    private function createYarn(string $skuPrefix = 'Y-S2-'): Material
    {
        return Material::query()->create([
            'sku' => $skuPrefix.bin2hex(random_bytes(3)),
            'type' => Material::TYPE_YARN,
            'name' => 'テスト糸',
            'unit' => 'kg',
        ]);
    }

    /**
     * 生機にレシピと糸の行を付ける。
     *
     * @param  Greige  $greige  明細の生機
     * @param  float  $lossRate  ロス率
     * @param  list<array{material: Material, qty_per_m: float}>  $lines  糸と 1m あたり kg
     * @return GreigeRecipe  保存したレシピ
     */
    private function attachRecipe(Greige $greige, float $lossRate, array $lines): GreigeRecipe
    {
        $recipe = GreigeRecipe::query()->create([
            'greige_id' => $greige->id,
            'loss_rate' => $lossRate,
            'weaving_cost' => 100,
        ]);
        foreach ($lines as $line) {
            GreigeRecipeLine::query()->create([
                'greige_recipe_id' => $recipe->id,
                'material_id' => $line['material']->id,
                'qty_per_m' => $line['qty_per_m'],
            ]);
        }

        return $recipe;
    }

    /**
     * 糸の実在庫を、増減記録の合計として置く。
     *
     * @param  Material  $material  対象の糸
     * @param  float  $qtyKg  増減合計（正のkg）
     * @return void 行の追加だけ行う
     */
    private function addStock(Material $material, float $qtyKg): void
    {
        YarnStockMovementRecorder::recordAdjustment(
            (int) $material->id,
            $qtyKg,
            '2026-12-01',
        );
    }

    /**
     * ③の通過テスト用に、各生機へレシピと足りる実在庫・引当を付ける。
     *
     * @param  PurchaseOrder  $order  生機発注。明細の生機ごとに付ける
     * @return void 行の追加だけ行う
     */
    private function addRecipesWithEnoughStock(PurchaseOrder $order): void
    {
        foreach ($order->lines as $line) {
            $greige = $line->greige;
            if ($greige === null) {
                continue;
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
            YarnStockMovementRecorder::recordAdjustment(
                (int) $material->id,
                10000.0,
                '2026-12-01',
            );
            YarnAllocation::query()->create([
                'purchase_order_id' => $order->id,
                'material_id' => $material->id,
                'qty_kg' => 10000.0,
            ]);
        }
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
