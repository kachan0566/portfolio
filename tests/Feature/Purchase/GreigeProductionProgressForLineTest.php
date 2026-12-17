<?php

namespace Tests\Feature\Purchase;

use App\Models\Purchase\GreigeProductionStartLine;
use App\Models\Purchase\PurchaseOrderLine;
use App\Models\Receiving\ReceivingLine;
use App\Support\Purchase\GreigeProductionProgress;
use App\Support\Purchase\PurchaseOrderStatus;
use App\Support\Purchase\PurchaseOrderType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * 決まり役 forLine が、控え列ではなく入荷実績の合計を入荷済みとすることを確認する。
 */
class GreigeProductionProgressForLineTest extends TestCase
{
    use RefreshDatabase;
    use PreparesGreigeProductionStartOrders;

    /**
     * S4-01-01: 明細ごとに実績を合算する。控えがずれても入荷済みは実績側。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_for_line_sums_actuals_per_line_and_ignores_received_cache(): void
    {
        $order = $this->makeOrder(PurchaseOrderType::GREIGE, PurchaseOrderStatus::ORDERED, [
            ['qty_tan' => '10.00', 'received_qty_tan' => '9.00'],
            ['qty_tan' => '8.00', 'received_qty_tan' => '3.00'],
        ]);
        $target = $order->lines[0];
        $other = $order->lines[1];

        $this->addStartQty($order, $target, '2.00', self::REQUEST_ID_P);
        $this->addStartQty($order, $target, '4.00', self::REQUEST_ID_Q);
        $this->addStartQty($order, $other, '1.00', self::REQUEST_ID_R);
        $this->addReceivingQty($target, '1.00');
        $this->addReceivingQty($target, '1.25');
        $this->addReceivingQty($other, '3.00');

        $before = $this->lineActualsSnapshot($target);
        $this->assertSame('9.00', $before['received_qty_tan']);
        $this->assertSame(['2.00', '4.00'], $before['start_qty_tans']);
        $this->assertSame(['1.00', '1.25'], $before['receiving_qty_tans']);

        $qty = GreigeProductionProgress::forLine($target);

        $this->assertSame(10.00, $qty['qty_tan']);
        $this->assertSame(6.00, $qty['started_qty_tan']);
        $this->assertSame(4.00, $qty['unstarted_qty_tan']);
        $this->assertSame(2.25, $qty['received_qty_tan']);
        $this->assertSame(3.75, $qty['in_progress_qty_tan']);
        $this->assertSame($before, $this->lineActualsSnapshot($target));
    }

    /**
     * 対象明細の控えと、開始実績・入荷明細の件数と qty_tan を控える。
     *
     * @param  PurchaseOrderLine  $line  対象明細
     * @return array{
     *     received_qty_tan: string,
     *     start_qty_tans: list<string>,
     *     receiving_qty_tans: list<string>
     * } 呼ぶ前後の比較用
     */
    private function lineActualsSnapshot(PurchaseOrderLine $line): array
    {
        $fresh = $line->fresh();

        return [
            'received_qty_tan' => (string) $fresh->received_qty_tan,
            'start_qty_tans' => GreigeProductionStartLine::query()
                ->where('purchase_order_line_id', $line->id)
                ->orderBy('id')
                ->pluck('qty_tan')
                ->map(fn ($qty) => (string) $qty)
                ->all(),
            'receiving_qty_tans' => ReceivingLine::query()
                ->where('purchase_order_line_id', $line->id)
                ->orderBy('id')
                ->pluck('qty_tan')
                ->map(fn ($qty) => (string) $qty)
                ->all(),
        ];
    }
}
