<?php

namespace App\Http\Controllers;

use App\Models\Purchase\PurchaseOrder;
use App\Support\Purchase\GreigeProductionProgress;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Str;
use Illuminate\View\View;

/**
 * 生機の生産開始画面を開く窓口。
 *
 * GET は決まり役 canOpenStart だけを見る。種類・状態・未生産の判定はここに書かない。
 * 出す数量は決まり役 forLine を使い、足し算はしない。
 * 登録（POST）はこの段階では扱わない。
 */
class GreigeProductionStartController extends Controller
{
    /**
     * 生産開始画面を開く。否なら発注詳細へ戻す。
     *
     * 処理の流れ:
     * 1. 発注を表から読む。無ければ 404
     * 2. canOpenStart が false なら、印を発行せず詳細へ戻し、共通エラーを1回出す
     * 3. true なら、明細の数量を forLine から渡し、UUID を hidden request_id に入れる。表には書かない
     *
     * @param  int  $purchase  発注の内部 ID。URL の発注配下を特定する
     * @return View|RedirectResponse  開始画面、または発注詳細へのリダイレクト
     */
    public function create(int $purchase): View|RedirectResponse
    {
        $order = PurchaseOrder::query()->findOrFail($purchase);

        if (! GreigeProductionProgress::canOpenStart($order)) {
            return redirect()
                ->route('purchases.show', $order->id)
                ->with('error', 'この発注では生産開始画面を開けません。');
        }

        $order->loadMissing(['supplier', 'lines.greige']);

        return view('purchases.greige-production-start.create', [
            'purchase' => $order,
            'lines' => $this->startScreenLines($order),
            'requestId' => (string) Str::uuid(),
        ]);
    }

    /**
     * 開始画面に出す明細1行分の品番と確認用数量を、決まり役から集める。
     *
     * 処理の流れ:
     * 1. 各明細で forLine を呼ぶ（発注・累計開始・開始可能・入荷済）
     * 2. 開始可能は unstarted_qty_tan。0 より大きいときだけ selectable を true にする
     * 3. 生産中と進捗名は渡さない
     *
     * @param  PurchaseOrder  $order  可と判定済みの生機発注。明細と生機マスタを読む
     * @return list<array{
     *     id: int,
     *     sku: string,
     *     qty_tan: float,
     *     started_qty_tan: float,
     *     unstarted_qty_tan: float,
     *     received_qty_tan: float,
     *     selectable: bool
     * }> 画面の行。並びは発注の明細順
     */
    private function startScreenLines(PurchaseOrder $order): array
    {
        $rows = [];
        foreach ($order->lines as $line) {
            $qty = GreigeProductionProgress::forLine($line);
            $rows[] = [
                'id' => (int) $line->id,
                'sku' => (string) ($line->greige?->sku ?? ''),
                'qty_tan' => $qty['qty_tan'],
                'started_qty_tan' => $qty['started_qty_tan'],
                'unstarted_qty_tan' => $qty['unstarted_qty_tan'],
                'received_qty_tan' => $qty['received_qty_tan'],
                'selectable' => $qty['unstarted_qty_tan'] > 0,
            ];
        }

        return $rows;
    }
}
