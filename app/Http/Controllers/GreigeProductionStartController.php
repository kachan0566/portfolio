<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreGreigeProductionStartRequest;
use App\Models\Purchase\PurchaseOrder;
use App\Services\Purchase\GreigeProductionStartRegistrar;
use App\Support\Purchase\GreigeProductionProgress;
use App\Support\Purchase\PurchaseOrderStatus;
use App\Support\Purchase\PurchaseOrderType;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * 生機の生産開始画面を開く窓口。
 *
 * GET は決まり役 canOpenStart だけを見る。種類・状態・未生産の判定はここに書かない。
 * 出す数量は決まり役 forLine を使い、足し算はしない。
 * POST は許可済みのうち selected がある行だけを本体へ。選択・数量の判定は本体。
 * 入口の可否 canOpenStart は登録では使わない。
 * kind が ok なら発注詳細へ。A／B／D は GET に戻さず、送られた印と入力を残して同じ画面に出す。
 * D は一文だけ。数量欄の赤枠と糸の表は出さない。
 * B の糸の表は、本体から渡された不足配列だけを出す。画面で計算しない。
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

        return $this->startScreenView($order, (string) Str::uuid());
    }

    /**
     * 生産開始の登録を受け取る。対象外なら本体の前で止める。
     *
     * 処理の流れ:
     * 1. FormRequest が許可外を拒否したあと、発注を表から読む。無ければ 404
     * 2. 生機でない、または下書き／キャンセル済みなら対象外（A／B／D にしない）
     * 3. selected が 1 の行だけを抜き、明細がその発注のものであるかを見る。混ざっていれば全体を対象外
     * 4. 対象なら、明細ID と今回開始だけを本体へ渡す。選択・数量の判定は本体
     * 5. kind が ok なら、本体の案内を success に載せて発注詳細へ
     * 6. それ以外は同じ開始画面に案内・欄の理由・糸の不足を渡す。D は一文だけ
     *
     * @param  StoreGreigeProductionStartRequest  $request  許可済みの POST。印と明細行を読む
     * @param  GreigeProductionStartRegistrar  $registrar  本体。対象外のときは呼ばない
     * @param  int  $purchase  URL の発注 ID
     * @return View|RedirectResponse  成功は発注詳細。A／B／D は同じ開始画面
     *
     * @throws HttpException  対象外のとき 403。許可外と同じく A／B／D にはしない
     */
    public function store(
        StoreGreigeProductionStartRequest $request,
        GreigeProductionStartRegistrar $registrar,
        int $purchase,
    ): View|RedirectResponse {
        $order = PurchaseOrder::query()->findOrFail($purchase);

        if (! $this->isGreigeStartTarget($order)) {
            abort(403);
        }

        $selected = $this->selectedStartLines($request);
        if (! $this->selectedLinesBelongToOrder($selected, $order)) {
            abort(403);
        }

        $requestId = (string) $request->input('request_id', '');
        $result = $registrar->register((int) $order->id, $requestId, $selected);

        if ($result['kind'] === 'ok') {
            return redirect()
                ->route('purchases.show', $order->id)
                ->with('success', $result['message']);
        }

        return $this->startScreenView(
            $order,
            $requestId,
            $result['message'],
            $result['line_errors'],
            (array) $request->input('lines', []),
            $result['yarn_shortages'] ?? [],
            $result['yarn_shortage_by_sku'] ?? [],
        );
    }

    /**
     * 登録の対象になる生機発注か。入口を開けるか（canOpenStart）とは別である。
     *
     * 生機であり、下書きでもキャンセル済みでもないとき true。
     * 未生産が 0 の発注も対象にする（残り 0 は本体の上限超過 A）。
     *
     * @param  PurchaseOrder  $order  URL から読んだ発注。種類と状態を見る
     * @return bool  対象なら true。糸・製品・下書き・キャンセル済みは false
     */
    private function isGreigeStartTarget(PurchaseOrder $order): bool
    {
        if ((string) $order->type !== PurchaseOrderType::GREIGE) {
            return false;
        }

        $status = (string) ($order->status ?? '');

        return $status !== PurchaseOrderStatus::DRAFT
            && $status !== PurchaseOrderStatus::CANCELLED;
    }

    /**
     * チェックが付いた行だけを、本体へ渡す形に並べる。
     *
     * selected が 1 の行だけ残す。数量の文字列はここでは直さない。
     * 未選択行に残っている数字は見ない。
     *
     * @param  StoreGreigeProductionStartRequest  $request  許可済みの lines 配列
     * @return list<array{purchase_order_line_id: int, qty_tan: mixed}>  選んだ行。0件もあり得る
     */
    private function selectedStartLines(StoreGreigeProductionStartRequest $request): array
    {
        $selected = [];
        foreach ((array) $request->input('lines', []) as $row) {
            if (! is_array($row)) {
                continue;
            }
            if ((string) ($row['selected'] ?? '') !== '1') {
                continue;
            }

            $selected[] = [
                'purchase_order_line_id' => (int) ($row['purchase_order_line_id'] ?? 0),
                'qty_tan' => $row['qty_tan'] ?? '',
            ];
        }

        return $selected;
    }

    /**
     * 選んだ明細IDが、すべてこの発注の明細か。
     *
     * 1件でも他発注・存在しない ID・0 なら false。選んだ行が 0 件のときは true
     * （0件は対象外ではなく、本体の入力不備 A）。
     *
     * @param  list<array{purchase_order_line_id: int, qty_tan: mixed}>  $selected  窓口が抜いた行
     * @param  PurchaseOrder  $order  対象判定済みの発注。明細 ID の集合と比べる
     * @return bool  すべて属する（または選んだ行が無い）とき true
     */
    private function selectedLinesBelongToOrder(array $selected, PurchaseOrder $order): bool
    {
        $order->loadMissing('lines');
        $orderLineIds = [];
        foreach ($order->lines as $line) {
            $orderLineIds[] = (int) $line->id;
        }

        foreach ($selected as $row) {
            $lineId = $row['purchase_order_line_id'];
            if ($lineId <= 0 || ! in_array($lineId, $orderLineIds, true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * 開始画面の Blade に、発注・明細数量・印と、案内を渡す。
     *
     * GET は新しい印。POST は送られてきた印と入力を入れる。数量の足し算はしない。
     * 案内が空のときは出さない。D では欄の理由と糸の不足は空のまま渡す（赤枠も糸の表も出さない）。
     * B の表は渡された yarnShortages と yarnShortageBySku だけを出す。
     *
     * @param  PurchaseOrder  $order  画面に出す発注。発注先と明細の生機を読む
     * @param  string  $requestId  hidden に入れる印。表には書かない
     * @param  string  $errorMessage  上部の一文。空なら案内を出さない
     * @param  array<int, string>  $lineErrors  明細の内部ID => 欄の理由。無ければ空
     * @param  array<int|string, mixed>  $postedLines  送られてきた lines。GET なら空
     * @param  list<array{material_sku: string, required_kg: float, stock_kg: float, shortage_kg: float}>  $yarnShortages  不足した糸。D は空
     * @param  array<string, array<string, float>>  $yarnShortageBySku  生機品番ごとの丸め前 kg。D は空
     * @return View  生産開始登録画面
     */
    private function startScreenView(
        PurchaseOrder $order,
        string $requestId,
        string $errorMessage = '',
        array $lineErrors = [],
        array $postedLines = [],
        array $yarnShortages = [],
        array $yarnShortageBySku = [],
    ): View {
        $order->loadMissing(['supplier', 'lines.greige']);

        return view('purchases.greige-production-start.create', [
            'purchase' => $order,
            'lines' => $this->startScreenLines($order),
            'requestId' => $requestId,
            'errorMessage' => $errorMessage,
            'lineErrors' => $lineErrors,
            'postedLines' => $postedLines,
            'yarnShortages' => $yarnShortages,
            'yarnShortageBySku' => $yarnShortageBySku,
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
