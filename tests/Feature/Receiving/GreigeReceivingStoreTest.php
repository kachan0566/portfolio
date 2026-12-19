<?php

namespace Tests\Feature\Receiving;

use App\Models\Master\Material;
use App\Models\Purchase\GreigeProductionStartLine;
use App\Models\Purchase\PurchaseOrder;
use App\Models\Purchase\PurchaseOrderLine;
use App\Models\Receiving\Receiving;
use App\Models\Receiving\ReceivingLine;
use App\Models\Yarn\YarnAllocation;
use App\Services\Receiving\ReceivingRegistrar;
use App\Support\Purchase\PurchaseOrderType;
use App\Support\Yarn\YarnInventory;
use App\Support\Yarn\YarnMovementReference;
use App\Support\Yarn\YarnMovementType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Purchase\PreparesGreigeProductionStartOrders;
use Tests\TestCase;

/**
 * 入荷 POST の許可リスト、対象外、画面表示後の上限、選択0件、選んだ明細だけを確認する。
 */
class GreigeReceivingStoreTest extends TestCase
{
    use RefreshDatabase;
    use PreparesGreigeProductionStartOrders;
    use AssertsGreigeReceivingSpec;

    /**
     * S3-02-01: 許可外項目があれば全体を拒否する。余分が無い送信は受付拒否にしない。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_rejects_disallowed_keys_without_continuing(): void
    {
        $order = $this->makeGreigeOrder();
        $line = $order->lines[0];
        $this->addStartQty($order, $line, '4.00');
        $before = $this->receivingDataSnapshot();
        $valid = $this->greigeStoreBody($order, $line, 1.00);

        $withReceivable = $valid;
        $withReceivable['in_progress_qty_tan'] = '4.00';
        $this->assertRejectedWithoutAbd($this->post(route('receivings.store'), $withReceivable), $before);

        $withStartedAt = $valid;
        $withStartedAt['started_at'] = '2026-12-18';
        $this->assertRejectedWithoutAbd($this->post(route('receivings.store'), $withStartedAt), $before);

        $withDisplayQty = $valid;
        $withDisplayQty['entries'][0]['in_progress_qty_tan'] = '4.00';
        $this->assertRejectedWithoutAbd($this->post(route('receivings.store'), $withDisplayQty), $before);

        $withRollNote = $valid;
        $withRollNote['entries'][0]['rolls'][0]['note'] = '確認用';
        $this->assertRejectedWithoutAbd($this->post(route('receivings.store'), $withRollNote), $before);

        $this->post(route('receivings.store'), $valid)
            ->assertRedirect(route('receivings.index'));
        $this->assertNotSame($before, $this->receivingDataSnapshot());
    }

    /**
     * NF-02-02（生機入荷）: CSRF の確認値がなければ更新を拒否する。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_rejects_post_without_csrf_token(): void
    {
        $order = $this->makeGreigeOrder();
        $line = $order->lines[0];
        $this->addStartQty($order, $line, '4.00');
        $before = $this->receivingDataSnapshot();
        $this->enableCsrfProtection();
        $this->get(route('receivings.create', ['type' => PurchaseOrderType::GREIGE]))->assertOk();

        $withoutToken = $this->greigeStoreBody($order, $line, 1.00);
        $rejected = $this->post(route('receivings.store'), $withoutToken);
        $this->assertFalse($rejected->isSuccessful());
        $this->assertNotAbd((string) $rejected->getContent());
        $this->assertSame($before, $this->receivingDataSnapshot());

        $withToken = $withoutToken;
        $withToken['_token'] = csrf_token();
        $this->post(route('receivings.store'), $withToken)
            ->assertRedirect(route('receivings.index'));
        $this->assertNotSame($before, $this->receivingDataSnapshot());
    }

    /**
     * S3-02-02: 存在しない発注は画面 POST で納品全体を止める。明細の所属は本体テスト。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_missing_purchase_order_stops_the_whole_receiving(): void
    {
        $order = $this->makeGreigeOrder();
        $line = $order->lines[0];
        $this->addStartQty($order, $line, '4.00');
        $before = $this->receivingDataSnapshot();

        $body = $this->greigeStoreBody($order, $line, 1.00);
        $body['po_id'] = 999999;
        $response = $this->post(route('receivings.store'), $body);

        $this->assertNotAbd((string) $response->getContent());
        $this->assertSame($before, $this->receivingDataSnapshot());
    }

    /**
     * S3-02-05: 画面表示後に上限が減った場合は最新の上限で判定する。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_uses_limit_at_submit_time_not_screen_open(): void
    {
        $remainingTwo = $this->makeGreigeOrder();
        $this->addStartQty($remainingTwo, $remainingTwo->lines[0], '4.00');
        $this->get(route('receivings.create', ['type' => PurchaseOrderType::GREIGE]))->assertOk();
        ReceivingRegistrar::register(
            (int) $remainingTwo->id,
            '2026-12-18',
            PurchaseOrderType::GREIGE,
            [$this->registrarEntry($remainingTwo->lines[0], 2.00)],
        );
        $beforeTwo = $this->receivingDataSnapshot();
        $responseTwo = $this->from(route('receivings.create', ['type' => PurchaseOrderType::GREIGE]))
            ->post(route('receivings.store'), $this->greigeStoreBody($remainingTwo, $remainingTwo->lines[0], 4.00));
        $responseTwo->assertRedirect(route('receivings.create', ['type' => PurchaseOrderType::GREIGE]));
        $responseTwo->assertSessionHas('error', '2反以下で入力してください。');
        $this->assertStringNotContainsString('開始していない明細は入荷できません。', (string) session('error'));
        $this->assertSame($beforeTwo, $this->receivingDataSnapshot());

        $remainingZero = $this->makeGreigeOrder();
        $this->addStartQty($remainingZero, $remainingZero->lines[0], '4.00', self::REQUEST_ID_Q);
        $this->get(route('receivings.create', ['type' => PurchaseOrderType::GREIGE]))->assertOk();
        ReceivingRegistrar::register(
            (int) $remainingZero->id,
            '2026-12-18',
            PurchaseOrderType::GREIGE,
            [$this->registrarEntry($remainingZero->lines[0], 4.00)],
        );
        $beforeZero = $this->receivingDataSnapshot();
        $responseZero = $this->from(route('receivings.create', ['type' => PurchaseOrderType::GREIGE]))
            ->post(route('receivings.store'), $this->greigeStoreBody($remainingZero, $remainingZero->lines[0], 4.00));
        $responseZero->assertRedirect(route('receivings.create', ['type' => PurchaseOrderType::GREIGE]));
        $responseZero->assertSessionHas('error', '0反以下で入力してください。');
        $this->assertStringNotContainsString('開始していない明細は入荷できません。', (string) session('error'));
        $this->assertSame($beforeZero, $this->receivingDataSnapshot());
    }

    /**
     * S3-02-07: 選択0件や従来の入力条件に合わない送信を止める。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_rejects_unselected_and_invalid_conventional_qty(): void
    {
        $order = $this->makeGreigeOrder();
        $line = $order->lines[0];
        $this->addStartQty($order, $line, '4.00');
        $before = $this->receivingDataSnapshot();
        $createUrl = route('receivings.create', ['type' => PurchaseOrderType::GREIGE]);

        $unselected = $this->greigeStoreBody($order, $line, 1.00, selected: false);
        $responseNone = $this->from($createUrl)->post(route('receivings.store'), $unselected);
        $responseNone->assertRedirect($createUrl);
        $this->assertNotAbd((string) $responseNone->getContent());
        $this->assertStringNotContainsString(self::START_QTY_FORMAT, (string) session('error'));
        $this->assertSame($before, $this->receivingDataSnapshot());

        $oddQty = $this->greigeStoreBody($order, $line, 0.1);
        $responseOdd = $this->from($createUrl)->post(route('receivings.store'), $oddQty);
        $responseOdd->assertRedirect($createUrl);
        $this->assertNotAbd((string) $responseOdd->getContent());
        $this->assertStringNotContainsString(self::START_QTY_FORMAT, (string) session('error'));
        $this->assertSame($before, $this->receivingDataSnapshot());

        $badRolls = $this->greigeStoreBody($order, $line, 1.00, [
            ['tan_qty' => 0.1, 'actual_qty_m' => 0],
        ]);
        $responseRolls = $this->from($createUrl)->post(route('receivings.store'), $badRolls);
        $responseRolls->assertRedirect($createUrl);
        $this->assertNotAbd((string) $responseRolls->getContent());
        $this->assertStringNotContainsString(self::START_QTY_FORMAT, (string) session('error'));
        $this->assertSame($before, $this->receivingDataSnapshot());
    }

    /**
     * S3-02-08: 一部開始・分割入荷を通し、選んだ明細だけを渡す。糸不足では止めない。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_passes_selected_partial_start_and_ignores_unselected(): void
    {
        $order = $this->makeReceivingMixedLines();
        $lineA = $order->lines[0];
        $lineB = $order->lines[1];
        $lineC = $order->lines[2];
        $lineD = $order->lines[3];
        $yarn = Material::query()->create([
            'sku' => 'Y-S3-02-08',
            'type' => Material::TYPE_YARN,
            'name' => 'テスト糸',
            'unit' => 'kg',
        ]);
        YarnAllocation::query()->create([
            'purchase_order_id' => $order->id,
            'material_id' => $yarn->id,
            'qty_kg' => 1.000,
        ]);
        $this->assertEqualsWithDelta(0.0, YarnInventory::effectiveStockKg((int) $yarn->id), 0.0001);
        $before = $this->receivingDataSnapshot();

        $body = $this->greigeStoreBody($order, $lineA, 1.00);
        $body['entries'][] = $this->greigeStoreBody($order, $lineB, 1.00, selected: false)['entries'][0];
        $body['entries'][] = $this->greigeStoreBody($order, $lineC, 1.00, selected: false)['entries'][0];
        $body['entries'][] = $this->greigeStoreBody($order, $lineD, 1.00, selected: false)['entries'][0];

        $this->post(route('receivings.store'), $body)
            ->assertRedirect(route('receivings.index'));

        $this->assertNotSame($before, $this->receivingDataSnapshot());
        $latest = Receiving::query()->orderByDesc('id')->first();
        $this->assertNotNull($latest);
        $this->assertSame(1, ReceivingLine::query()->where('receiving_id', $latest->id)->count());
        $this->assertSame(1, ReceivingLine::query()->where('receiving_id', $latest->id)->where('purchase_order_line_id', $lineA->id)->count());
        $this->assertSame(0, ReceivingLine::query()->where('receiving_id', $latest->id)->where('purchase_order_line_id', $lineB->id)->count());
        $this->assertSame(0, ReceivingLine::query()->where('receiving_id', $latest->id)->where('purchase_order_line_id', $lineC->id)->count());
        $this->assertSame(0, ReceivingLine::query()->where('receiving_id', $latest->id)->where('purchase_order_line_id', $lineD->id)->count());
        $this->assertSame($before['start_lines'], $this->receivingDataSnapshot()['start_lines']);
        $this->assertSame($before['yarn_movements'], $this->receivingDataSnapshot()['yarn_movements']);
        $this->assertSame($before['yarn_allocations'], $this->receivingDataSnapshot()['yarn_allocations']);
        $this->assertEqualsWithDelta(0.0, YarnInventory::effectiveStockKg((int) $yarn->id), 0.0001);
    }

    /**
     * NF-02-01（糸入荷）: 許可外項目があれば全体を拒否する。余分が無い送信は通す。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_yarn_post_uses_the_same_allow_list(): void
    {
        $order = $this->makeYarnRemaining100Kg();
        $line = $order->lines[0];
        $before = $this->receivingDataSnapshot();
        $valid = $this->yarnStoreBody($order, $line, 10.0);

        $withExtra = $valid;
        $withExtra['remaining'] = '90';
        $this->assertRejectedWithoutAbd($this->post(route('receivings.store'), $withExtra), $before);

        $this->post(route('receivings.store'), $valid)
            ->assertRedirect(route('receivings.index'));
        $this->assertNotSame($before, $this->receivingDataSnapshot());
    }

    /**
     * R-09-01: 糸の入荷を登録し、数量を反映できる。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_yarn_receiving_via_entries_updates_qty_and_stock(): void
    {
        $order = $this->makeYarnRemaining100Kg();
        $line = $order->lines[0];
        $beforeStock = YarnInventory::effectiveStockKg((int) $line->material_id);

        $this->post(route('receivings.store'), $this->yarnStoreBody($order, $line, 10.0))
            ->assertRedirect(route('receivings.index'));

        $receivingLine = ReceivingLine::query()
            ->where('purchase_order_line_id', $line->id)
            ->first();
        $this->assertNotNull($receivingLine);
        $this->assertEqualsWithDelta(10.000, (float) $receivingLine->qty_kg, 0.0001);
        $this->assertEqualsWithDelta(
            10.000,
            (float) PurchaseOrderLine::query()->findOrFail($line->id)->received_qty_kg,
            0.0001
        );
        $this->assertDatabaseHas('yarn_stock_movements', [
            'material_id' => $line->material_id,
            'movement_type' => YarnMovementType::RECEIVING,
            'qty_kg' => 10.000,
            'reference_type' => YarnMovementReference::RECEIVING_LINE,
            'reference_id' => $receivingLine->id,
        ]);
        $this->assertEqualsWithDelta(
            $beforeStock + 10.000,
            YarnInventory::effectiveStockKg((int) $line->material_id),
            0.0001
        );
        $this->assertSame(0, GreigeProductionStartLine::query()->count());
    }

    /**
     * 本体へ渡す生機1行を、反と実測つきで作る。
     *
     * @param  \App\Models\Purchase\PurchaseOrderLine  $line  対象明細
     * @param  float  $qtyTan  今回入荷（反）
     * @return array{purchase_order_line_id: int, qty_tan: float, qty_meters: int, roll_lines: list<array{tan_qty: float, actual_qty_m: float}>}
     */
    private function registrarEntry($line, float $qtyTan): array
    {
        $meters = $qtyTan * (float) $line->meters_per_tan;

        return [
            'purchase_order_line_id' => (int) $line->id,
            'qty_tan' => $qtyTan,
            'qty_meters' => (int) $meters,
            'roll_lines' => [
                ['tan_qty' => $qtyTan, 'actual_qty_m' => $meters],
            ],
        ];
    }

    /**
     * 糸の入荷を画面と同じ entries で送る配列を返す。
     *
     * @param  PurchaseOrder  $order  対象の糸発注
     * @param  \App\Models\Purchase\PurchaseOrderLine  $line  選ぶ明細
     * @param  float  $qtyKg  今回入荷（kg）
     * @return array<string, mixed>  receivings.store へ送る本体
     */
    private function yarnStoreBody(PurchaseOrder $order, $line, float $qtyKg): array
    {
        return [
            'type' => PurchaseOrderType::YARN,
            'po_id' => $order->id,
            'date' => '2026-12-18',
            'entries' => [[
                'selected' => '1',
                'po_line_id' => $line->id,
                'qty_kg' => $qtyKg,
            ]],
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
}
