<?php

namespace App\Support\Purchase;

use App\Models\Purchase\GreigeProductionStartLine;
use App\Models\Purchase\PurchaseOrder;
use App\Models\Purchase\PurchaseOrderLine;
use App\Models\Receiving\ReceivingLine;
use App\Support\Qty\QtyHelper;

/**
 * 生機の明細数量（未生産・累計開始など）と、生産開始画面を開いてよいかの判定。
 *
 * 読み取りだけである。表には書かない。窓口と発注詳細は、このクラスの結果だけを使う。
 * 未生産の足し算や、種類・状態の判定を、画面側に書かない。
 */
class GreigeProductionProgress
{
    /**
     * 発注明細1行の数量と進捗名を返す。
     *
     * 処理の流れ:
     * 1. 発注反数は明細の qty_tan を使う
     * 2. 累計開始は、その明細の開始実績 qty_tan を足す
     * 3. 入荷済みは、その明細の入荷実績 qty_tan を足す。控え列 received_qty_tan は使わない
     * 4. 未生産（開始可能と同じ）は発注 − 累計開始。入荷済は引かない
     * 5. 生産中は累計開始 − 累計入荷。負なら 0 反にする。実績そのものは補正しない
     *
     * 進捗名は、画面への反映が後続のため、今は空文字を返す。
     *
     * @param  PurchaseOrderLine  $line  数量を求める発注明細。qty_tan と開始実績・入荷実績の参照に使う
     * @return array{
     *     qty_tan: float,
     *     started_qty_tan: float,
     *     unstarted_qty_tan: float,
     *     in_progress_qty_tan: float,
     *     received_qty_tan: float,
     *     production_progress: string,
     *     receiving_progress: string
     * } 明細1行の反数と進捗名
     */
    public static function forLine(PurchaseOrderLine $line): array
    {
        $qtyTan = self::roundTanQty((float) ($line->qty_tan ?? 0));
        $startedQtyTan = self::startedQtyTanForLine((int) $line->id);
        $receivedQtyTan = self::receivedQtyTanForLine((int) $line->id);
        $unstartedQtyTan = self::roundTanQty($qtyTan - $startedQtyTan);
        $inProgressQtyTan = self::roundTanQty($startedQtyTan - $receivedQtyTan);
        if ($inProgressQtyTan < 0) {
            $inProgressQtyTan = 0.0;
        }

        return [
            'qty_tan' => $qtyTan,
            'started_qty_tan' => $startedQtyTan,
            'unstarted_qty_tan' => $unstartedQtyTan,
            'in_progress_qty_tan' => $inProgressQtyTan,
            'received_qty_tan' => $receivedQtyTan,
            'production_progress' => '',
            'receiving_progress' => '',
        ];
    }

    /**
     * この発注の生産開始画面を開いてよいかを返す。
     *
     * 次をすべて満たすとき true。1つでも欠ければ false。
     * 1. 発注の種類が生機
     * 2. 状態が下書きでもキャンセル済みでもない
     * 3. forLine の unstarted_qty_tan が 0 より大きい明細が1件でもある
     *
     * 糸の実在庫や入荷済は見ない。未生産の判定は forLine に任せ、ここでは足し算しない。
     *
     * @param  PurchaseOrder  $order  判定する発注。種類・状態と明細の取得に使う
     * @return bool  開いてよいとき true
     */
    public static function canOpenStart(PurchaseOrder $order): bool
    {
        if ((string) $order->type !== PurchaseOrderType::GREIGE) {
            return false;
        }

        $status = (string) ($order->status ?? '');
        if ($status === PurchaseOrderStatus::DRAFT || $status === PurchaseOrderStatus::CANCELLED) {
            return false;
        }

        $order->loadMissing('lines');
        foreach ($order->lines as $line) {
            if (self::forLine($line)['unstarted_qty_tan'] > 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * 指定した発注明細の開始実績 qty_tan を合計する。
     *
     * @param  int  $purchaseOrderLineId  発注明細の id。開始実績表の purchase_order_line_id と一致比較する
     * @return float  累計開始反数。実績が無いときは 0.0
     */
    private static function startedQtyTanForLine(int $purchaseOrderLineId): float
    {
        $sum = GreigeProductionStartLine::query()
            ->where('purchase_order_line_id', $purchaseOrderLineId)
            ->sum('qty_tan');

        return self::roundTanQty((float) $sum);
    }

    /**
     * 指定した発注明細の入荷実績 qty_tan を合計する。
     *
     * 表 receiving_lines の qty_tan を足す。発注明細の控え列 received_qty_tan は見ない。
     * 実績が無いときは 0.0 を返す。
     *
     * @param  int  $purchaseOrderLineId  発注明細の id。入荷明細の purchase_order_line_id と一致比較する
     * @return float  累計入荷反数。実績が無いときは 0.0
     */
    private static function receivedQtyTanForLine(int $purchaseOrderLineId): float
    {
        $sum = ReceivingLine::query()
            ->where('purchase_order_line_id', $purchaseOrderLineId)
            ->sum('qty_tan');

        return self::roundTanQty((float) $sum);
    }

    /**
     * 反数を小数第2位にそろえる。
     *
     * 0.25 刻みへの丸めはしない。未生産 0.25 を 0 にしないためである。
     *
     * @param  float  $qtyTan  そろえる反数
     * @return float  小数第2位の反数
     */
    private static function roundTanQty(float $qtyTan): float
    {
        return round($qtyTan, QtyHelper::TAN_DECIMALS);
    }
}
