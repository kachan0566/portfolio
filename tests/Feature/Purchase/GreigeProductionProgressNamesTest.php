<?php

namespace Tests\Feature\Purchase;

use App\Models\Purchase\GreigeProductionStartLine;
use App\Models\Purchase\PurchaseOrder;
use App\Models\Purchase\PurchaseOrderLine;
use App\Models\Receiving\ReceivingLine;
use App\Models\Yarn\YarnAllocation;
use App\Models\Yarn\YarnStockMovement;
use App\Support\Purchase\GreigeProductionProgress;
use App\Support\Purchase\PurchaseOrderStages;
use App\Support\Purchase\PurchaseOrderStatus;
use App\Support\Purchase\PurchaseOrderType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * 決まり役が、明細と発注全体に同じ決まりで進捗名を付けることを確認する。
 *
 * 画面は開かない。手動工程は進捗名に使わない。
 */
class GreigeProductionProgressNamesTest extends TestCase
{
    use RefreshDatabase;
    use PreparesGreigeProductionStartOrders;

    /** 同じテストメソッド内で開始登録の印が重ならないようにする連番 */
    private int $requestSeq = 0;

    /**
     * S4-01-02: 開始前・入荷前は発注済／未入荷。実績は増やさない。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_returns_ordered_and_not_received_before_start_or_receiving(): void
    {
        $order = $this->makeOrder(PurchaseOrderType::GREIGE, PurchaseOrderStatus::ORDERED, [
            ['qty_tan' => '10.00'],
        ]);
        $line = $order->lines[0];
        $before = $this->startAndReceivingSnapshot($order);

        $fromLine = GreigeProductionProgress::forLine($line);
        $fromOrder = GreigeProductionProgress::forOrder($order);

        foreach ([$fromLine, $fromOrder] as $qty) {
            $this->assertSame(10.00, $qty['unstarted_qty_tan']);
            $this->assertSame(0.00, $qty['in_progress_qty_tan']);
            $this->assertSame(0.00, $qty['received_qty_tan']);
            $this->assertSame('発注済', $qty['production_progress']);
            $this->assertSame('未入荷', $qty['receiving_progress']);
        }
        $this->assertSame($before, $this->startAndReceivingSnapshot($order));
    }

    /**
     * S4-01-03: 一部開始は入荷の有無と別に一部生産中。入荷4でも未開始が残れば一部生産中のまま。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_keeps_partial_production_independent_of_receiving(): void
    {
        $cases = [
            ['received' => null, 'receiving_progress' => '未入荷', 'in_progress' => 4.00],
            ['received' => '2.00', 'receiving_progress' => '一部入荷', 'in_progress' => 2.00],
            ['received' => '4.00', 'receiving_progress' => '一部入荷', 'in_progress' => 0.00],
        ];

        foreach ($cases as $case) {
            $order = $this->makeOrder(PurchaseOrderType::GREIGE, PurchaseOrderStatus::ORDERED, [
                ['qty_tan' => '10.00'],
            ]);
            $line = $order->lines[0];
            $this->addStartQty($order, $line, '4.00', $this->nextRequestId());
            if ($case['received'] !== null) {
                $this->addReceivingQty($line, $case['received']);
            }

            $fromLine = GreigeProductionProgress::forLine($line);
            $fromOrder = GreigeProductionProgress::forOrder($order);

            foreach ([$fromLine, $fromOrder] as $qty) {
                $this->assertSame(6.00, $qty['unstarted_qty_tan']);
                $this->assertSame($case['in_progress'], $qty['in_progress_qty_tan']);
                $this->assertSame('一部生産中', $qty['production_progress']);
                $this->assertSame($case['receiving_progress'], $qty['receiving_progress']);
            }
            $this->assertSame($fromLine['production_progress'], $fromOrder['production_progress']);
            $this->assertSame($fromLine['receiving_progress'], $fromOrder['receiving_progress']);
        }
    }

    /**
     * S4-01-04: 全量開始は未入荷なら生産中。全量入荷なら生産進捗は空文字／入荷済み。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_distinguishes_fully_started_from_fully_received(): void
    {
        $cases = [
            ['received' => null, 'production' => '生産中', 'receiving' => '未入荷'],
            ['received' => '4.00', 'production' => '生産中', 'receiving' => '一部入荷'],
            ['received' => '10.00', 'production' => '', 'receiving' => '入荷済み'],
        ];

        foreach ($cases as $case) {
            $order = $this->makeOrder(PurchaseOrderType::GREIGE, PurchaseOrderStatus::ORDERED, [
                ['qty_tan' => '10.00'],
            ]);
            $line = $order->lines[0];
            $this->addStartQty($order, $line, '10.00', $this->nextRequestId());
            if ($case['received'] !== null) {
                $this->addReceivingQty($line, $case['received']);
            }

            $fromLine = GreigeProductionProgress::forLine($line);
            $fromOrder = GreigeProductionProgress::forOrder($order);

            foreach ([$fromLine, $fromOrder] as $qty) {
                $this->assertSame($case['production'], $qty['production_progress']);
                $this->assertSame($case['receiving'], $qty['receiving_progress']);
                $this->assertNotSame('発注済', $qty['production_progress']);
                if ($case['production'] === '') {
                    $this->assertNotSame('生産中', $qty['production_progress']);
                }
            }
        }
    }

    /**
     * S4-01-05: 発注全体は合計数量で判定する。明細Aの全量入荷だけで発注全体を入荷済みにしない。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_for_order_names_use_order_totals_not_one_fully_received_line(): void
    {
        $order = $this->makeWholeOrderJudgement();
        $lineA = $order->lines[0];
        $lineB = $order->lines[1];
        $before = $this->orderActualsSnapshot($order);

        $fromOrder = GreigeProductionProgress::forOrder($order);
        $fromA = GreigeProductionProgress::forLine($lineA);
        $fromB = GreigeProductionProgress::forLine($lineB);

        $this->assertSame(10.00, $fromOrder['qty_tan']);
        $this->assertSame(4.00, $fromOrder['started_qty_tan']);
        $this->assertSame(6.00, $fromOrder['unstarted_qty_tan']);
        $this->assertSame(4.00, $fromOrder['received_qty_tan']);
        $this->assertSame(0.00, $fromOrder['in_progress_qty_tan']);
        $this->assertSame('一部生産中', $fromOrder['production_progress']);
        $this->assertSame('一部入荷', $fromOrder['receiving_progress']);

        $this->assertSame(4.00, $fromA['qty_tan']);
        $this->assertSame(4.00, $fromA['started_qty_tan']);
        $this->assertSame(0.00, $fromA['unstarted_qty_tan']);
        $this->assertSame(4.00, $fromA['received_qty_tan']);
        $this->assertSame(0.00, $fromA['in_progress_qty_tan']);
        $this->assertSame('', $fromA['production_progress']);
        $this->assertSame('入荷済み', $fromA['receiving_progress']);

        $this->assertSame(6.00, $fromB['qty_tan']);
        $this->assertSame(0.00, $fromB['started_qty_tan']);
        $this->assertSame(6.00, $fromB['unstarted_qty_tan']);
        $this->assertSame(0.00, $fromB['received_qty_tan']);
        $this->assertSame(0.00, $fromB['in_progress_qty_tan']);
        $this->assertSame('発注済', $fromB['production_progress']);
        $this->assertSame('未入荷', $fromB['receiving_progress']);
        $this->assertSame($before, $this->orderActualsSnapshot($order));

        $bothFull = $this->makeWholeOrderJudgement();
        $this->addStartQty($bothFull, $bothFull->lines[1], '6.00', $this->nextRequestId());
        $this->addReceivingQty($bothFull->lines[1], '6.00');
        $beforeFull = $this->orderActualsSnapshot($bothFull);

        $fullOrder = GreigeProductionProgress::forOrder($bothFull);

        $this->assertSame(10.00, $fullOrder['started_qty_tan']);
        $this->assertSame(0.00, $fullOrder['unstarted_qty_tan']);
        $this->assertSame(10.00, $fullOrder['received_qty_tan']);
        $this->assertSame(0.00, $fullOrder['in_progress_qty_tan']);
        $this->assertSame('', $fullOrder['production_progress']);
        $this->assertSame('入荷済み', $fullOrder['receiving_progress']);
        $this->assertSame($beforeFull, $this->orderActualsSnapshot($bothFull));
    }

    /**
     * S4-01-06: 開始より多い旧入荷でも生産中は 0 反。開始実績は増やさない。織編機投入済は返さない。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_keeps_legacy_receiving_and_does_not_return_weaving_stage(): void
    {
        $cases = [
            [
                'started' => null,
                'received' => '2.00',
                'started_qty' => 0.00,
                'unstarted' => 10.00,
                'received_qty' => 2.00,
                'production' => '発注済',
                'receiving' => '一部入荷',
            ],
            [
                'started' => null,
                'received' => '10.00',
                'started_qty' => 0.00,
                'unstarted' => 10.00,
                'received_qty' => 10.00,
                'production' => '',
                'receiving' => '入荷済み',
            ],
            [
                'started' => '2.00',
                'received' => '4.00',
                'started_qty' => 2.00,
                'unstarted' => 8.00,
                'received_qty' => 4.00,
                'production' => '一部生産中',
                'receiving' => '一部入荷',
            ],
        ];

        foreach ($cases as $case) {
            $order = $this->makeOrder(PurchaseOrderType::GREIGE, PurchaseOrderStatus::ORDERED, [
                ['qty_tan' => '10.00', 'received_qty_tan' => $case['received']],
            ]);
            $line = $order->lines[0];
            $line->update(['stage' => PurchaseOrderStages::GREIGE_WEAVING]);
            if ($case['started'] !== null) {
                $this->addStartQty($order, $line, $case['started'], $this->nextRequestId());
            }
            $this->addReceivingQty($line, $case['received']);

            $beforeStarts = GreigeProductionStartLine::query()->count();
            $qty = GreigeProductionProgress::forOrder($order);

            $this->assertSame(0.00, $qty['in_progress_qty_tan']);
            $this->assertSame($case['started_qty'], $qty['started_qty_tan']);
            $this->assertSame($case['unstarted'], $qty['unstarted_qty_tan']);
            $this->assertSame($case['received_qty'], $qty['received_qty_tan']);
            $this->assertSame($case['production'], $qty['production_progress']);
            $this->assertSame($case['receiving'], $qty['receiving_progress']);
            $this->assertNotSame(PurchaseOrderStages::GREIGE_WEAVING, $qty['production_progress']);
            $this->assertNotSame(PurchaseOrderStages::GREIGE_WEAVING, $qty['receiving_progress']);
            $this->assertSame($beforeStarts, GreigeProductionStartLine::query()->count());
            $this->assertSame($case['received'], (string) $line->fresh()->received_qty_tan);
        }
    }

    /**
     * S4-01-07: 返すキーは数量5つと進捗名2つ。同じ入力を繰り返しても保存内容は変わらない。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_returns_same_keys_and_does_not_change_saved_rows(): void
    {
        $single = $this->makeOrder(PurchaseOrderType::GREIGE, PurchaseOrderStatus::ORDERED, [
            ['qty_tan' => '10.00', 'received_qty_tan' => '9.00'],
        ]);
        $singleLine = $single->lines[0];
        $this->addStartQty($single, $singleLine, '2.00', $this->nextRequestId());
        $this->addStartQty($single, $singleLine, '4.00', $this->nextRequestId());
        $this->addReceivingQty($singleLine, '1.00');
        $this->addReceivingQty($singleLine, '1.25');

        $fromLine1 = GreigeProductionProgress::forLine($singleLine);
        $fromOrder1 = GreigeProductionProgress::forOrder($single);
        $fromLine2 = GreigeProductionProgress::forLine($singleLine);
        $fromOrder2 = GreigeProductionProgress::forOrder($single);

        $this->assertSame($this->progressKeys(), array_keys($fromLine1));
        $this->assertSame($this->progressKeys(), array_keys($fromOrder1));
        $this->assertSame($fromLine1, $fromOrder1);
        $this->assertSame($fromLine1, $fromLine2);
        $this->assertSame($fromOrder1, $fromOrder2);
        $this->assertSame(10.00, $fromLine1['qty_tan']);
        $this->assertSame(6.00, $fromLine1['started_qty_tan']);
        $this->assertSame(4.00, $fromLine1['unstarted_qty_tan']);
        $this->assertSame(2.25, $fromLine1['received_qty_tan']);
        $this->assertSame(3.75, $fromLine1['in_progress_qty_tan']);
        $this->assertSame('一部生産中', $fromLine1['production_progress']);
        $this->assertSame('一部入荷', $fromLine1['receiving_progress']);

        $mixed = $this->makeOrder(PurchaseOrderType::GREIGE, PurchaseOrderStatus::ORDERED, [
            ['qty_tan' => '10.00', 'received_qty_tan' => '9.00'],
            ['qty_tan' => '8.00', 'received_qty_tan' => '3.00'],
        ]);
        $target = $mixed->lines[0];
        $other = $mixed->lines[1];
        $this->addStartQty($mixed, $target, '2.00', $this->nextRequestId());
        $this->addStartQty($mixed, $target, '4.00', $this->nextRequestId());
        $this->addStartQty($mixed, $other, '1.00', $this->nextRequestId());
        $this->addReceivingQty($target, '1.00');
        $this->addReceivingQty($target, '1.25');
        $this->addReceivingQty($other, '3.00');
        $before = $this->fullPersistenceSnapshot($mixed);

        $targetLine1 = GreigeProductionProgress::forLine($target);
        $mixedOrder1 = GreigeProductionProgress::forOrder($mixed);
        $targetLine2 = GreigeProductionProgress::forLine($target);
        $mixedOrder2 = GreigeProductionProgress::forOrder($mixed);

        $this->assertSame($this->progressKeys(), array_keys($targetLine1));
        $this->assertSame($this->progressKeys(), array_keys($mixedOrder1));
        $this->assertSame(10.00, $targetLine1['qty_tan']);
        $this->assertSame(6.00, $targetLine1['started_qty_tan']);
        $this->assertSame(4.00, $targetLine1['unstarted_qty_tan']);
        $this->assertSame(2.25, $targetLine1['received_qty_tan']);
        $this->assertSame(3.75, $targetLine1['in_progress_qty_tan']);
        $this->assertSame('一部生産中', $targetLine1['production_progress']);
        $this->assertSame('一部入荷', $targetLine1['receiving_progress']);
        $this->assertSame(18.00, $mixedOrder1['qty_tan']);
        $this->assertSame(7.00, $mixedOrder1['started_qty_tan']);
        $this->assertSame(11.00, $mixedOrder1['unstarted_qty_tan']);
        $this->assertSame(5.25, $mixedOrder1['received_qty_tan']);
        $this->assertSame(1.75, $mixedOrder1['in_progress_qty_tan']);
        $this->assertSame('一部生産中', $mixedOrder1['production_progress']);
        $this->assertSame('一部入荷', $mixedOrder1['receiving_progress']);
        $this->assertNotSame(3.75, $mixedOrder1['in_progress_qty_tan']);
        $this->assertSame($targetLine1, $targetLine2);
        $this->assertSame($mixedOrder1, $mixedOrder2);
        $this->assertSame($before, $this->fullPersistenceSnapshot($mixed));
    }

    /**
     * 全体判定の2明細（Aは全量開始・全量入荷、Bは未開始）を作る。
     *
     * @return PurchaseOrder  明細順は A, B
     */
    private function makeWholeOrderJudgement(): PurchaseOrder
    {
        $order = $this->makeOrder(PurchaseOrderType::GREIGE, PurchaseOrderStatus::ORDERED, [
            ['qty_tan' => '4.00', 'received_qty_tan' => '4.00'],
            ['qty_tan' => '6.00'],
        ]);
        $this->addStartQty($order, $order->lines[0], '4.00', $this->nextRequestId());
        $this->addReceivingQty($order->lines[0], '4.00');

        return $order->fresh(['lines']);
    }

    /**
     * 決まり役が返すキーの並びを返す。
     *
     * @return list<string> 数量5つと進捗名2つ
     */
    private function progressKeys(): array
    {
        return [
            'qty_tan',
            'started_qty_tan',
            'unstarted_qty_tan',
            'in_progress_qty_tan',
            'received_qty_tan',
            'production_progress',
            'receiving_progress',
        ];
    }

    /**
     * 同じテストメソッド内で重ならない開始登録の印を返す。
     *
     * request_id は表全体で unique のため、ループで印Pを使い回さない。
     *
     * @return string  36文字の印
     */
    private function nextRequestId(): string
    {
        $this->requestSeq++;

        return sprintf('bbbbbbbb-bbbb-bbbb-bbbb-%012d', $this->requestSeq);
    }

    /**
     * 開始実績と入荷明細の件数・数量を控える。
     *
     * @param  PurchaseOrder  $order  対象発注
     * @return array{start_qty_tans: list<string>, receiving_qty_tans: list<string>} 呼ぶ前後の比較用
     */
    private function startAndReceivingSnapshot(PurchaseOrder $order): array
    {
        $lineIds = $order->lines->pluck('id')->all();

        return [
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

    /**
     * 控え列と開始実績・入荷明細を控える。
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

    /**
     * 発注・明細控え・開始実績・入荷明細・糸の増減・引当を控える。
     *
     * @param  PurchaseOrder  $order  対象発注
     * @return array<string, mixed> 呼ぶ前後の比較用
     */
    private function fullPersistenceSnapshot(PurchaseOrder $order): array
    {
        return [
            'orders' => PurchaseOrder::query()
                ->orderBy('id')
                ->get(['id', 'status', 'type'])
                ->toArray(),
            'lines' => PurchaseOrderLine::query()
                ->orderBy('id')
                ->get(['id', 'qty_tan', 'received_qty_tan', 'stage'])
                ->toArray(),
            'starts' => GreigeProductionStartLine::query()
                ->orderBy('id')
                ->get(['id', 'purchase_order_line_id', 'qty_tan'])
                ->toArray(),
            'receiving_lines' => ReceivingLine::query()
                ->orderBy('id')
                ->get(['id', 'purchase_order_line_id', 'qty_tan'])
                ->toArray(),
            'movements' => YarnStockMovement::query()
                ->orderBy('id')
                ->get(['id', 'material_id', 'qty_kg'])
                ->toArray(),
            'allocations' => YarnAllocation::query()
                ->orderBy('id')
                ->get(['id', 'purchase_order_id', 'material_id', 'qty_kg'])
                ->toArray(),
        ];
    }
}
