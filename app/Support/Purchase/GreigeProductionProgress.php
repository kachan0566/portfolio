<?php

namespace App\Support\Purchase;

use App\Models\Purchase\GreigeProductionStartLine;
use App\Models\Purchase\PurchaseOrder;
use App\Models\Purchase\PurchaseOrderLine;
use App\Models\Receiving\ReceivingLine;
use App\Support\Qty\QtyHelper;

/**
 * 生機の明細数量（未生産・累計開始など）と、生産・入荷の進捗名、開始画面を開いてよいかの判定。
 *
 * 読み取りだけである。表には書かない。窓口と発注詳細は、このクラスの結果だけを使う。
 * 未生産の足し算や、進捗名の判定を、画面側に書かない。手動工程（明細の stage）は使わない。
 */
class GreigeProductionProgress
{
    /** 生産進捗。開始実績がなく、全量入荷ではないとき */
    public const PRODUCTION_ORDERED = '発注済';

    /** 生産進捗。発注の一部だけ開始しているとき（開始分が全部入荷していても、未開始がある間） */
    public const PRODUCTION_PARTIAL = '一部生産中';

    /** 生産進捗。発注の全量を開始し、未入荷があるとき */
    public const PRODUCTION_IN_PROGRESS = '生産中';

    /** 入荷進捗。入荷実績がまだないとき */
    public const RECEIVING_NONE = '未入荷';

    /** 入荷進捗。入荷が発注の一部のとき */
    public const RECEIVING_PARTIAL = '一部入荷';

    /** 入荷進捗。発注の全量が入荷したとき */
    public const RECEIVING_DONE = '入荷済み';

    /**
     * 発注明細1行の数量と進捗名を返す。
     *
     * 処理の流れ:
     * 1. 発注反数は明細の qty_tan を使う
     * 2. 累計開始は、その明細の開始実績 qty_tan を足す
     * 3. 入荷済みは、その明細の入荷実績 qty_tan を足す。控え列 received_qty_tan は使わない
     * 4. 未生産（開始可能と同じ）は発注 − 累計開始。入荷済は引かない
     * 5. 生産中は累計開始 − 累計入荷。負なら 0 反にする。実績そのものは補正しない
     * 6. 進捗名は、この明細の数量に共有の決まりを当てる。明細の stage は見ない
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
     * } 明細1行の反数と進捗名。生産進捗を出さないときは空文字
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
            'production_progress' => self::productionProgressName($qtyTan, $startedQtyTan, $receivedQtyTan),
            'receiving_progress' => self::receivingProgressName($qtyTan, $receivedQtyTan),
        ];
    }

    /**
     * 発注1件の数量と進捗名を返す。見る単位が発注全体なだけで、キーは forLine と同じ。
     *
     * 処理の流れ:
     * 1. 各明細の forLine から、発注反数・累計開始・入荷済みを足す
     * 2. 未生産は発注全体の発注 − 累計開始
     * 3. 生産中（入荷可能と同じ）は発注全体の累計開始 − 累計入荷。負なら 0 反にする
     * 4. 明細ごとの生産中を足さない（明細で 0 にしたあとだと、発注全体の差とずれる）
     * 5. 進捗名は、発注全体の数量に同じ決まりを当てる。明細の名前を混ぜない
     *
     * @param  PurchaseOrder  $order  数量を求める発注。明細の取得に使う
     * @return array{
     *     qty_tan: float,
     *     started_qty_tan: float,
     *     unstarted_qty_tan: float,
     *     in_progress_qty_tan: float,
     *     received_qty_tan: float,
     *     production_progress: string,
     *     receiving_progress: string
     * } 発注全体の反数と進捗名。生産進捗を出さないときは空文字
     *
     * @see forLine() 明細1行。同じキー
     */
    public static function forOrder(PurchaseOrder $order): array
    {
        $order->loadMissing('lines');

        $qtyTan = 0.0;
        $startedQtyTan = 0.0;
        $receivedQtyTan = 0.0;
        foreach ($order->lines as $line) {
            $row = self::forLine($line);
            $qtyTan += $row['qty_tan'];
            $startedQtyTan += $row['started_qty_tan'];
            $receivedQtyTan += $row['received_qty_tan'];
        }

        $qtyTan = self::roundTanQty($qtyTan);
        $startedQtyTan = self::roundTanQty($startedQtyTan);
        $receivedQtyTan = self::roundTanQty($receivedQtyTan);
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
            'production_progress' => self::productionProgressName($qtyTan, $startedQtyTan, $receivedQtyTan),
            'receiving_progress' => self::receivingProgressName($qtyTan, $receivedQtyTan),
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
     * 数量から生産進捗の名前を返す。
     *
     * 上から当てる。全量入荷を開始実績の有無より優先する。
     * 1. 累計入荷が発注以上 → 空文字（「発注済」「一部生産中」「生産中」は返さない）
     * 2. 累計開始が無く、全量入荷ではない → 発注済
     * 3. 発注の一部だけ開始 → 一部生産中（開始分が全部入荷して生産中が 0 反でも、未開始がある間はこれ）
     * 4. 発注の全量を開始し、未入荷がある → 生産中
     *
     * @param  float  $qtyTan  発注反数（この単位の合計。明細ならその明細、発注なら全体）
     * @param  float  $startedQtyTan  累計開始反数
     * @param  float  $receivedQtyTan  累計入荷反数。入荷実績の合計であり、控え列ではない
     * @return string  生産進捗の名前。出さないときは空文字
     */
    private static function productionProgressName(
        float $qtyTan,
        float $startedQtyTan,
        float $receivedQtyTan,
    ): string {
        if ($receivedQtyTan >= $qtyTan) {
            return '';
        }

        if ($startedQtyTan <= 0) {
            return self::PRODUCTION_ORDERED;
        }

        if ($startedQtyTan < $qtyTan) {
            return self::PRODUCTION_PARTIAL;
        }

        return self::PRODUCTION_IN_PROGRESS;
    }

    /**
     * 数量から入荷進捗の名前を返す。
     *
     * 1. 累計入荷が無い → 未入荷
     * 2. 累計入荷が発注の一部 → 一部入荷
     * 3. 累計入荷が発注以上 → 入荷済み
     *
     * @param  float  $qtyTan  発注反数（この単位の合計）
     * @param  float  $receivedQtyTan  累計入荷反数。入荷実績の合計であり、控え列ではない
     * @return string  入荷進捗の名前
     */
    private static function receivingProgressName(float $qtyTan, float $receivedQtyTan): string
    {
        if ($receivedQtyTan <= 0) {
            return self::RECEIVING_NONE;
        }

        if ($receivedQtyTan < $qtyTan) {
            return self::RECEIVING_PARTIAL;
        }

        return self::RECEIVING_DONE;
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
