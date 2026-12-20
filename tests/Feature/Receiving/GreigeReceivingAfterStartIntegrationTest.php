<?php

namespace Tests\Feature\Receiving;

use App\Models\Purchase\GreigeProductionStart;
use App\Models\Purchase\GreigeProductionStartLine;
use App\Models\Purchase\PurchaseOrder;
use App\Models\Receiving\Receiving;
use App\Models\Receiving\ReceivingLine;
use App\Models\Yarn\YarnAllocation;
use App\Models\Yarn\YarnStockMovement;
use App\Support\Purchase\PurchaseOrderStatus;
use App\Support\Purchase\PurchaseOrderType;
use App\Support\Qty\QtyHelper;
use App\Support\Yarn\YarnMovementType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Purchase\PreparesGreigeIntegrationTests;
use Tests\Feature\Purchase\PreparesGreigeProductionStartOrders;
use Tests\TestCase;

/**
 * IT3: 開始登録したあと、入荷画面・入荷登録・糸が動かないことを確認する。
 */
class GreigeReceivingAfterStartIntegrationTest extends TestCase
{
    use RefreshDatabase;
    use PreparesGreigeProductionStartOrders;
    use PreparesGreigeIntegrationTests;
    use AssertsGreigeReceivingSpec;

    /** 成功時の開始案内 */
    private const START_SUCCESS = '生産開始を登録しました。';

    /**
     * IT3-01: 開始した分だけ入荷画面に出る。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_receiving_screen_shows_only_started_qty_after_start_post(): void
    {
        $prepared = $this->makeStartedTwoLineReceivingOrder();
        $order = $prepared['order'];
        $lineA = $order->lines[0];
        $lineB = $order->lines[1];

        $html = $this->get(route('receivings.create', ['type' => PurchaseOrderType::GREIGE]))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('>入荷可能<', $html);
        $this->assertStringContainsString($order->code, $html);
        $fourTan = QtyHelper::formatTanCount(4.0).'反';
        $this->assertStringContainsString('入荷可能 '.$fourTan, $html);

        $rows = $this->poLinesFromCreateHtml($html)[(string) $order->id];
        $byId = [];
        foreach ($rows as $row) {
            $byId[(int) $row['id']] = $row;
        }
        $this->assertTrue($byId[(int) $lineA->id]['selectable']);
        $this->assertEqualsWithDelta(4.0, (float) $byId[(int) $lineA->id]['remaining_tan'], 0.0001);
        $this->assertFalse($byId[(int) $lineB->id]['selectable']);
        $this->assertEqualsWithDelta(0.0, (float) $byId[(int) $lineB->id]['remaining_tan'], 0.0001);
    }

    /**
     * IT3-02: 開始した分だけ入荷でき、超過と未開始は止まる。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_receiving_after_start_passes_within_limit_and_stops_over_or_unstarted(): void
    {
        $createUrl = route('receivings.create', ['type' => PurchaseOrderType::GREIGE]);

        $within = $this->makeStartedTwoLineReceivingOrder();
        $withinOrder = $within['order'];
        $withinA = $withinOrder->lines[0];
        $withinB = $withinOrder->lines[1];
        $this->post(route('receivings.store'), $this->greigeStoreBody($withinOrder, $withinA, 1.00))
            ->assertRedirect(route('receivings.index'));
        $latest = Receiving::query()->orderByDesc('id')->first();
        $this->assertNotNull($latest);
        $this->assertSame(1, ReceivingLine::query()->where('receiving_id', $latest->id)->count());
        $this->assertSame(1, ReceivingLine::query()
            ->where('receiving_id', $latest->id)
            ->where('purchase_order_line_id', $withinA->id)
            ->where('qty_tan', '1.00')
            ->count());
        $this->assertSame(0, ReceivingLine::query()
            ->where('purchase_order_line_id', $withinB->id)
            ->count());

        $over = $this->makeStartedTwoLineReceivingOrder();
        $overOrder = $over['order'];
        $overA = $overOrder->lines[0];
        $overBefore = $this->receivingDataSnapshot();
        $overResponse = $this->from($createUrl)
            ->post(route('receivings.store'), $this->greigeStoreBody($overOrder, $overA, 4.25));
        $overResponse->assertRedirect($createUrl);
        $overResponse->assertSessionHas('error', '4反以下で入力してください。');
        $this->assertSame($overBefore['receivings'], $this->receivingDataSnapshot()['receivings']);
        $this->assertSame('4.00', (string) GreigeProductionStartLine::query()
            ->where('purchase_order_line_id', $overA->id)
            ->value('qty_tan'));

        $unstarted = $this->makeStartedTwoLineReceivingOrder();
        $unstartedOrder = $unstarted['order'];
        $unstartedA = $unstartedOrder->lines[0];
        $unstartedB = $unstartedOrder->lines[1];
        $unstartedBefore = $this->receivingDataSnapshot();
        $unstartedBody = $this->greigeStoreBody($unstartedOrder, $unstartedA, 1.00);
        $unstartedBody['entries'][] = $this->greigeStoreBody($unstartedOrder, $unstartedB, 1.00)['entries'][0];
        $unstartedResponse = $this->from($createUrl)
            ->post(route('receivings.store'), $unstartedBody);
        $unstartedResponse->assertRedirect($createUrl);
        $unstartedResponse->assertSessionHas('error', '開始していない明細は入荷できません。');
        $this->assertStringNotContainsString('反以下', (string) session('error'));
        $this->assertSame($unstartedBefore['receivings'], $this->receivingDataSnapshot()['receivings']);
        $this->assertSame(0, GreigeProductionStartLine::query()
            ->where('purchase_order_line_id', $unstartedB->id)
            ->count());
    }

    /**
     * IT3-03: 入荷しても開始実績と糸は動かない。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_receiving_after_start_does_not_change_start_or_yarn(): void
    {
        $order = $this->makeOrder(PurchaseOrderType::GREIGE, PurchaseOrderStatus::ORDERED, [
            ['qty_tan' => '10.00'],
        ]);
        $this->setLineMetersTo40($order);
        $line = $order->lines[0];
        $yarn = $this->attachSpecRecipeStockAndAllocation($order, $line, 10.000, 10.000, 'Y-IT3-03');

        $start = $this->startFromScreen($order, [
            ['id' => (int) $line->id, 'qty' => '0.50', 'selected' => true],
        ]);
        $start['response']->assertRedirect(route('purchases.show', $order->id));
        $start['response']->assertSessionHas('success', self::START_SUCCESS);

        $startRow = GreigeProductionStart::query()->where('purchase_order_id', $order->id)->firstOrFail();
        $startLine = GreigeProductionStartLine::query()
            ->where('greige_production_start_id', $startRow->id)
            ->firstOrFail();
        $consumption = YarnStockMovement::query()
            ->where('material_id', $yarn->id)
            ->where('movement_type', YarnMovementType::CONSUMPTION)
            ->firstOrFail();
        $allocation = YarnAllocation::query()
            ->where('purchase_order_id', $order->id)
            ->where('material_id', $yarn->id)
            ->firstOrFail();
        $this->assertSame('0.50', (string) $startLine->qty_tan);
        $this->assertEqualsWithDelta(-5.000, (float) $consumption->qty_kg, 0.0001);
        $this->assertEqualsWithDelta(5.000, (float) $allocation->qty_kg, 0.0001);

        $this->post(route('receivings.store'), $this->greigeStoreBody($order, $line, 0.50))
            ->assertRedirect(route('receivings.index'));

        $this->assertSame((int) $startRow->id, (int) GreigeProductionStart::query()
            ->where('purchase_order_id', $order->id)
            ->value('id'));
        $this->assertSame(1, GreigeProductionStart::query()->where('purchase_order_id', $order->id)->count());
        $this->assertSame((int) $startLine->id, (int) $startLine->fresh()->id);
        $this->assertSame('0.50', (string) $startLine->fresh()->qty_tan);
        $this->assertSame((int) $consumption->id, (int) $consumption->fresh()->id);
        $this->assertEqualsWithDelta(-5.000, (float) $consumption->fresh()->qty_kg, 0.0001);
        $this->assertSame((int) $allocation->id, (int) $allocation->fresh()->id);
        $this->assertEqualsWithDelta(5.000, (float) $allocation->fresh()->qty_kg, 0.0001);
        $this->assertEqualsWithDelta(5.000, (float) YarnStockMovement::query()
            ->where('material_id', $yarn->id)
            ->sum('qty_kg'), 0.0001);
    }

    /**
     * 開始してから入荷する2明細を作り、A だけ 4.00 反開始する。
     *
     * @return array{order: PurchaseOrder, yarn: \App\Models\Master\Material}
     */
    private function makeStartedTwoLineReceivingOrder(): array
    {
        $order = $this->makeTwoLineGreigeForIntegration();
        $lineA = $order->lines[0];
        $yarn = $this->attachSpecRecipeStockAndAllocation(
            $order,
            $lineA,
            100.000,
            100.000,
            'Y-IT3-'.bin2hex(random_bytes(3)),
        );
        $start = $this->startFromScreen($order, [
            ['id' => (int) $lineA->id, 'qty' => '4.00', 'selected' => true],
            ['id' => (int) $order->lines[1]->id, 'qty' => '1.00', 'selected' => false],
        ]);
        $start['response']->assertRedirect(route('purchases.show', $order->id));
        $start['response']->assertSessionHas('success', self::START_SUCCESS);

        return [
            'order' => $order->fresh(['lines.greige']),
            'yarn' => $yarn,
        ];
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
