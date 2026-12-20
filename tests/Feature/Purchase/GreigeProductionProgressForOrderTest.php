<?php

namespace Tests\Feature\Purchase;

use App\Models\Purchase\GreigeProductionStartLine;
use App\Models\Purchase\PurchaseOrder;
use App\Models\Receiving\ReceivingLine;
use App\Support\Purchase\GreigeProductionProgress;
use App\Support\Purchase\PurchaseOrderStatus;
use App\Support\Purchase\PurchaseOrderType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * 決まり役 forOrder が、発注全体の累計で差を求め、控え列を見ないことを確認する。
 */
class GreigeProductionProgressForOrderTest extends TestCase
{
    use RefreshDatabase;
    use PreparesGreigeProductionStartOrders;

    /**
     * 明細が1行の発注では、forOrder は forLine と同じ数量になる。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_for_order_matches_for_line_when_the_order_has_one_line(): void
    {
        $order = $this->makeOrder(PurchaseOrderType::GREIGE, PurchaseOrderStatus::ORDERED, [
            ['qty_tan' => '10.00', 'received_qty_tan' => '9.00'],
        ]);
        $line = $order->lines[0];
        $this->addStartQty($order, $line, '2.00', self::REQUEST_ID_P);
        $this->addStartQty($order, $line, '4.00', self::REQUEST_ID_Q);
        $this->addReceivingQty($line, '1.00');
        $this->addReceivingQty($line, '1.25');

        $fromLine = GreigeProductionProgress::forLine($line);
        $fromOrder = GreigeProductionProgress::forOrder($order);

        $this->assertSame($fromLine['qty_tan'], $fromOrder['qty_tan']);
        $this->assertSame($fromLine['started_qty_tan'], $fromOrder['started_qty_tan']);
        $this->assertSame($fromLine['unstarted_qty_tan'], $fromOrder['unstarted_qty_tan']);
        $this->assertSame($fromLine['received_qty_tan'], $fromOrder['received_qty_tan']);
        $this->assertSame($fromLine['in_progress_qty_tan'], $fromOrder['in_progress_qty_tan']);
        $this->assertSame($fromLine['production_progress'], $fromOrder['production_progress']);
        $this->assertSame($fromLine['receiving_progress'], $fromOrder['receiving_progress']);
        $this->assertSame('一部生産中', $fromOrder['production_progress']);
        $this->assertSame('一部入荷', $fromOrder['receiving_progress']);
    }

    /**
     * 複数明細は発注全体の累計で差を出す。明細ごとの生産中を足さない。控えは見ない。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_for_order_uses_order_totals_not_sum_of_line_in_progress(): void
    {
        $order = $this->makeOrder(PurchaseOrderType::GREIGE, PurchaseOrderStatus::ORDERED, [
            ['qty_tan' => '10.00', 'received_qty_tan' => '9.00'],
            ['qty_tan' => '8.00', 'received_qty_tan' => '3.00'],
        ]);
        $overReceived = $order->lines[0];
        $startedOnly = $order->lines[1];

        $this->addStartQty($order, $overReceived, '2.00', self::REQUEST_ID_P);
        $this->addReceivingQty($overReceived, '4.00');
        $this->addStartQty($order, $startedOnly, '4.00', self::REQUEST_ID_Q);

        $before = $this->orderActualsSnapshot($order);
        $this->assertSame(['9.00', '3.00'], $before['received_qty_tans']);

        $lineOver = GreigeProductionProgress::forLine($overReceived);
        $lineStarted = GreigeProductionProgress::forLine($startedOnly);
        $this->assertSame(0.0, $lineOver['in_progress_qty_tan']);
        $this->assertSame(4.0, $lineStarted['in_progress_qty_tan']);

        $qty = GreigeProductionProgress::forOrder($order);

        $this->assertSame(18.00, $qty['qty_tan']);
        $this->assertSame(6.00, $qty['started_qty_tan']);
        $this->assertSame(12.00, $qty['unstarted_qty_tan']);
        $this->assertSame(4.00, $qty['received_qty_tan']);
        $this->assertSame(2.00, $qty['in_progress_qty_tan']);
        $this->assertNotSame(
            $lineOver['in_progress_qty_tan'] + $lineStarted['in_progress_qty_tan'],
            $qty['in_progress_qty_tan'],
        );
        $this->assertSame($before, $this->orderActualsSnapshot($order));
    }

    /**
     * 開始がなく入荷だけある発注は、生産中を 0 反にする。開始実績は作らない。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_for_order_floors_negative_in_progress_and_does_not_invent_starts(): void
    {
        $order = $this->makeOrder(PurchaseOrderType::GREIGE, PurchaseOrderStatus::ORDERED, [
            ['qty_tan' => '10.00', 'received_qty_tan' => '2.00'],
        ]);
        $this->addReceivingQty($order->lines[0], '2.00');

        $beforeStarts = GreigeProductionStartLine::query()->count();
        $qty = GreigeProductionProgress::forOrder($order);

        $this->assertSame(10.00, $qty['qty_tan']);
        $this->assertSame(0.00, $qty['started_qty_tan']);
        $this->assertSame(10.00, $qty['unstarted_qty_tan']);
        $this->assertSame(2.00, $qty['received_qty_tan']);
        $this->assertSame(0.00, $qty['in_progress_qty_tan']);
        $this->assertSame($beforeStarts, GreigeProductionStartLine::query()->count());
    }

    /**
     * 発注の控えと、全明細の開始実績・入荷明細の件数と qty_tan を控える。
     *
     * @param  PurchaseOrder  $order  対象発注
     * @return array{
     *     received_qty_tans: list<string>,
     *     start_qty_tans: list<string>,
     *     receiving_qty_tans: list<string>
     * } 呼ぶ前後の比較用
     */
    private function orderActualsSnapshot(PurchaseOrder $order): array
    {
        $lineIds = $order->lines->pluck('id')->all();

        return [
            'received_qty_tans' => $order->lines()
                ->orderBy('line_no')
                ->pluck('received_qty_tan')
                ->map(fn ($qty) => (string) $qty)
                ->all(),
            'start_qty_tans' => GreigeProductionStartLine::query()
                ->whereIn('purchase_order_line_id', $lineIds)
                ->orderBy('id')
                ->pluck('qty_tan')
                ->map(fn ($qty) => (string) $qty)
                ->all(),
            'receiving_qty_tans' => ReceivingLine::query()
                ->whereIn('purchase_order_line_id', $lineIds)
                ->orderBy('id')
                ->pluck('qty_tan')
                ->map(fn ($qty) => (string) $qty)
                ->all(),
        ];
    }
}
