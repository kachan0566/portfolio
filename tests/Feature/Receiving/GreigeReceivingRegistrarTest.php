<?php

namespace Tests\Feature\Receiving;

use App\Models\Purchase\GreigeProductionStartLine;
use App\Models\Purchase\PurchaseOrderLine;
use App\Models\Receiving\Receiving;
use App\Models\Receiving\ReceivingLine;
use App\Models\Yarn\YarnAllocation;
use App\Models\Yarn\YarnStockMovement;
use App\Services\Receiving\ReceivingRegistrar;
use App\Support\Purchase\PurchaseOrderStatus;
use App\Support\Purchase\PurchaseOrderType;
use App\Support\Yarn\YarnInventory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Tests\Feature\Purchase\PreparesGreigeProductionStartOrders;
use Tests\TestCase;

/**
 * 生機入荷の本体 register が、書く前に開始実績と追加入荷可能を見ることを確認する。
 */
class GreigeReceivingRegistrarTest extends TestCase
{
    use RefreshDatabase;
    use PreparesGreigeProductionStartOrders;
    use AssertsGreigeReceivingSpec;

    /**
     * S3-02-09: 同じ明細が複数行にある場合も上限を超えない。文言は合格条件にしない。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_duplicate_line_ids_stop_the_whole_receiving(): void
    {
        $order = $this->makeGreigeOrder();
        $line = $order->lines[0];
        $this->addStartQty($order, $line, '4.00');
        $before = $this->receivingDataSnapshot();

        try {
            ReceivingRegistrar::register(
                (int) $order->id,
                '2026-12-18',
                PurchaseOrderType::GREIGE,
                [
                    $this->greigeEntry($line, 3.00),
                    $this->greigeEntry($line, 3.00),
                ],
            );
            $this->fail('同じ明細が2行でも例外にならなかった');
        } catch (InvalidArgumentException $e) {
            $this->assertNotAbd($e->getMessage());
        }

        $this->assertSame($before, $this->receivingDataSnapshot());
    }

    /**
     * S3-02-02: 別発注の明細や存在しない明細を混ぜたら、納品全体を止める。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_foreign_or_missing_lines_stop_the_whole_receiving(): void
    {
        $orderA = $this->makeGreigeOrder();
        $this->addStartQty($orderA, $orderA->lines[0], '4.00');
        $orderB = $this->makeGreigeOrder();
        $this->addStartQty($orderB, $orderB->lines[0], '4.00', self::REQUEST_ID_Q);
        $before = $this->receivingDataSnapshot();

        try {
            ReceivingRegistrar::register(
                (int) $orderA->id,
                '2026-12-18',
                PurchaseOrderType::GREIGE,
                [
                    $this->greigeEntry($orderA->lines[0], 1.00),
                    $this->greigeEntry($orderB->lines[0], 1.00),
                ],
            );
            $this->fail('別発注の明細を混ぜても例外にならなかった');
        } catch (InvalidArgumentException $e) {
            $this->assertNotAbd($e->getMessage());
        }
        $this->assertSame($before, $this->receivingDataSnapshot());

        $missing = $this->greigeEntry($orderA->lines[0], 1.00);
        $missing['purchase_order_line_id'] = 999999;
        try {
            ReceivingRegistrar::register(
                (int) $orderA->id,
                '2026-12-18',
                PurchaseOrderType::GREIGE,
                [
                    $this->greigeEntry($orderA->lines[0], 1.00),
                    $missing,
                ],
            );
            $this->fail('無い明細IDを混ぜても例外にならなかった');
        } catch (InvalidArgumentException $e) {
            $this->assertNotAbd($e->getMessage());
        }
        $this->assertSame($before, $this->receivingDataSnapshot());
    }

    /**
     * S3-02-03: 開始実績なしを数量の上限超過と区別する。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_missing_start_record_stops_without_limit_message(): void
    {
        $caseA = $this->makeOrder(PurchaseOrderType::GREIGE, PurchaseOrderStatus::ORDERED, [
            ['qty_tan' => '10.00'],
            ['qty_tan' => '8.00'],
        ]);
        $this->addStartQty($caseA, $caseA->lines[0], '4.00', self::REQUEST_ID_P);
        $this->assertStoppedAsMissingStart($caseA, [
            $this->greigeEntry($caseA->lines[0], 1.00),
            $this->greigeEntry($caseA->lines[1], 1.00),
        ], (int) $caseA->lines[1]->id);

        $caseB = $this->makeOrder(PurchaseOrderType::GREIGE, PurchaseOrderStatus::ORDERED, [
            ['qty_tan' => '10.00'],
            ['qty_tan' => '8.00', 'received_qty_tan' => '2.00'],
        ]);
        $this->addStartQty($caseB, $caseB->lines[0], '4.00', self::REQUEST_ID_Q);
        $this->addReceivingQty($caseB->lines[1], '2.00');
        $this->assertStoppedAsMissingStart($caseB, [
            $this->greigeEntry($caseB->lines[0], 1.00),
            $this->greigeEntry($caseB->lines[1], 1.00),
        ], (int) $caseB->lines[1]->id);

        $caseC = $this->makeOrder(PurchaseOrderType::GREIGE, PurchaseOrderStatus::ORDERED, [
            ['qty_tan' => '10.00'],
            ['qty_tan' => '8.00'],
            ['qty_tan' => '5.00'],
        ]);
        $this->addStartQty($caseC, $caseC->lines[0], '4.00', self::REQUEST_ID_R);
        $this->addStartQty($caseC, $caseC->lines[2], '1.00', '44444444-4444-4444-4444-444444444444');
        $this->assertStoppedAsMissingStart($caseC, [
            $this->greigeEntry($caseC->lines[0], 1.00),
            $this->greigeEntry($caseC->lines[1], 1.00),
            $this->greigeEntry($caseC->lines[2], 1.25),
        ], (int) $caseC->lines[1]->id);
    }

    /**
     * S3-02-04: 明細ごとの上限ちょうどを通し、超過を止める。発注残や別明細は使わない。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_qty_at_receivable_limit_passes_and_over_limit_stops(): void
    {
        $order = $this->makeOrder(PurchaseOrderType::GREIGE, PurchaseOrderStatus::ORDERED, [
            ['qty_tan' => '10.00'],
            ['qty_tan' => '8.00'],
        ]);
        $lineA = $order->lines[0];
        $lineB = $order->lines[1];
        $this->addStartQty($order, $lineA, '2.00', self::REQUEST_ID_P);
        $this->addStartQty($order, $lineA, '4.00', self::REQUEST_ID_Q);
        $this->addReceivingQty($lineA, '2.00');
        $this->addStartQty($order, $lineB, '2.00', self::REQUEST_ID_R);
        $this->addReceivingQty($lineB, '1.00');

        $ok = ReceivingRegistrar::register(
            (int) $order->id,
            '2026-12-18',
            PurchaseOrderType::GREIGE,
            [$this->greigeEntry($lineA, 4.00)],
        );
        $this->assertNotEmpty($ok['code']);
        $this->assertSame(
            6.00,
            (float) PurchaseOrderLine::query()->findOrFail($lineA->id)->received_qty_tan
        );
        $this->assertSame(1, ReceivingLine::query()->where('purchase_order_line_id', $lineB->id)->count());
        $this->assertEqualsWithDelta(
            1.00,
            (float) ReceivingLine::query()->where('purchase_order_line_id', $lineB->id)->value('qty_tan'),
            0.0001
        );

        $order2 = $this->makeOrder(PurchaseOrderType::GREIGE, PurchaseOrderStatus::ORDERED, [
            ['qty_tan' => '10.00'],
            ['qty_tan' => '8.00'],
        ]);
        $line2A = $order2->lines[0];
        $line2B = $order2->lines[1];
        $this->addStartQty($order2, $line2A, '2.00', '44444444-4444-4444-4444-444444444444');
        $this->addStartQty($order2, $line2A, '4.00', '55555555-5555-5555-5555-555555555555');
        $this->addReceivingQty($line2A, '2.00');
        $this->addStartQty($order2, $line2B, '2.00', '66666666-6666-6666-6666-666666666666');
        $this->addReceivingQty($line2B, '1.00');
        $before = $this->receivingDataSnapshot();

        try {
            ReceivingRegistrar::register(
                (int) $order2->id,
                '2026-12-18',
                PurchaseOrderType::GREIGE,
                [$this->greigeEntry($line2A, 4.25)],
            );
            $this->fail('上限超過でも例外にならなかった');
        } catch (InvalidArgumentException $e) {
            $this->assertSame('4反以下で入力してください。', $e->getMessage());
            $this->assertStringNotContainsString('8反', $e->getMessage());
        }

        $this->assertSame($before, $this->receivingDataSnapshot());
    }

    /**
     * S3-02-06: 複数の上限超過を明細ごとに示し、全体を止める。通る明細だけ残さない。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_multiple_over_limit_lines_list_sku_and_stop_all(): void
    {
        $order = $this->makeOrder(PurchaseOrderType::GREIGE, PurchaseOrderStatus::ORDERED, [
            ['qty_tan' => '10.00'],
            ['qty_tan' => '8.00'],
            ['qty_tan' => '5.00'],
        ]);
        $lineA = $order->lines[0];
        $lineB = $order->lines[1];
        $lineC = $order->lines[2];
        $this->addStartQty($order, $lineA, '4.00', self::REQUEST_ID_P);
        $this->addStartQty($order, $lineB, '2.00', self::REQUEST_ID_Q);
        $this->addStartQty($order, $lineC, '1.00', self::REQUEST_ID_R);
        $skuB = (string) $lineB->greige->sku;
        $skuC = (string) $lineC->greige->sku;
        $before = $this->receivingDataSnapshot();

        try {
            ReceivingRegistrar::register(
                (int) $order->id,
                '2026-12-18',
                PurchaseOrderType::GREIGE,
                [
                    $this->greigeEntry($lineA, 1.00),
                    $this->greigeEntry($lineB, 2.25),
                    $this->greigeEntry($lineC, 1.25),
                ],
            );
            $this->fail('複数超過でも例外にならなかった');
        } catch (InvalidArgumentException $e) {
            $this->assertSame(
                '（'.$skuB.'）2反以下で入力してください。 （'.$skuC.'）1反以下で入力してください。',
                $e->getMessage()
            );
        }

        $this->assertSame($before, $this->receivingDataSnapshot());
    }

    /**
     * 通った生機入荷は実績を残し、糸の増減と引当は変えない。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_successful_greige_receiving_does_not_touch_yarn(): void
    {
        $order = $this->makeGreigeOrder();
        $line = $order->lines[0];
        $this->addStartQty($order, $line, '3.00');
        $yarnMovements = YarnStockMovement::query()->count();
        $yarnAllocations = YarnAllocation::query()->count();
        $stockByMaterial = [];
        foreach (YarnAllocation::query()->pluck('material_id')->unique() as $materialId) {
            $stockByMaterial[(int) $materialId] = YarnInventory::effectiveStockKg((int) $materialId);
        }

        $result = ReceivingRegistrar::register(
            (int) $order->id,
            '2026-12-18',
            PurchaseOrderType::GREIGE,
            [$this->greigeEntry($line, 1.00)],
        );

        $this->assertNotEmpty($result['code']);
        $this->assertSame(1, Receiving::query()->where('code', $result['code'])->count());
        $this->assertSame(1, ReceivingLine::query()->where('purchase_order_line_id', $line->id)->count());
        $this->assertSame($yarnMovements, YarnStockMovement::query()->count());
        $this->assertSame($yarnAllocations, YarnAllocation::query()->count());
        foreach ($stockByMaterial as $materialId => $stockKg) {
            $this->assertEqualsWithDelta($stockKg, YarnInventory::effectiveStockKg($materialId), 0.0001);
        }
    }

    /**
     * 開始なしで止め、上限超過の案内は出さず、開始実績も作らない。
     *
     * @param  \App\Models\Purchase\PurchaseOrder  $order  対象発注
     * @param  list<array<string, mixed>>  $entries  本体へ渡す行
     * @param  int  $notStartedLineId  開始実績を作ってはいけない明細
     * @return void 合否は PHPUnit のアサーションで判定する
     */
    private function assertStoppedAsMissingStart($order, array $entries, int $notStartedLineId): void
    {
        $before = $this->receivingDataSnapshot();

        try {
            ReceivingRegistrar::register(
                (int) $order->id,
                '2026-12-18',
                PurchaseOrderType::GREIGE,
                $entries,
            );
            $this->fail('開始なしでも例外にならなかった');
        } catch (InvalidArgumentException $e) {
            $this->assertSame('開始していない明細は入荷できません。', $e->getMessage());
            $this->assertStringNotContainsString('反以下', $e->getMessage());
        }

        $this->assertSame($before, $this->receivingDataSnapshot());
        $this->assertSame(0, GreigeProductionStartLine::query()->where('purchase_order_line_id', $notStartedLineId)->count());
    }

    /**
     * 本体へ渡す生機1行を、反と実測つきで作る。
     *
     * @param  PurchaseOrderLine  $line  対象明細。長さは meters_per_tan
     * @param  float  $qtyTan  今回入荷（反）
     * @return array{purchase_order_line_id: int, qty_tan: float, qty_meters: int, roll_lines: list<array{tan_qty: float, actual_qty_m: float}>}
     */
    private function greigeEntry(PurchaseOrderLine $line, float $qtyTan): array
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

}
