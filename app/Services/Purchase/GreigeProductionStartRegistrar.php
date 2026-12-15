<?php

namespace App\Services\Purchase;

use App\Models\Purchase\PurchaseOrderLine;
use App\Support\Purchase\GreigeProductionProgress;
use App\Support\Qty\QtyHelper;

/**
 * 生機の生産開始を登録する本体。公開は register 1つ。
 *
 * 窓口が対象と選んだ行だけを渡す。許可外・対象外はこのクラスに来ない。
 * 選択・数量で止まったら kind=A。通ったら同じメソッドの糸の確認へ進む（いまは未実装）。
 * 入口の可否 canOpenStart は使わない。保存は⑤。
 */
class GreigeProductionStartRegistrar
{
    /**
     * 選んだ明細と今回開始を受け取り、認められるか判定してから後続へ進める。
     *
     * 処理の流れ:
     * 1. 選んだ行が 0 件なら A（欄の理由なし）
     * 2. 同じ明細IDが2件以上なら A（合算しない）
     * 3. 各行の今回開始を文字列のまま見て、数字でなければ形式の A
     * 4. 数字なら 0.25反刻みかを見て、登録時点の開始可能と比べる
     * 5. 形式・上限の不備が1件でもあれば全体 A。通ったら保存せず、糸の確認の位置へ進む
     *
     * @param  int  $purchaseOrderId  URL の発注 ID。対象判定済みの生機発注。糸の確認で使う
     * @param  string  $requestId  画面の印（UUID文字列）。表へはまだ書かない
     * @param  list<array{purchase_order_line_id: int, qty_tan: mixed}>  $lines  選んだ行だけ。今回開始は文字列のまま
     * @return array{kind: string, message: string, line_errors: array<int, string>}  A のとき案内と欄の理由。通過は案内を空にする
     */
    public function register(int $purchaseOrderId, string $requestId, array $lines): array
    {
        if (count($lines) === 0) {
            return [
                'kind' => 'A',
                'message' => '対象の明細を1件以上選んでください',
                'line_errors' => [],
            ];
        }

        $lineIds = [];
        foreach ($lines as $row) {
            $lineIds[] = $row['purchase_order_line_id'];
        }
        if (count($lineIds) !== count(array_unique($lineIds))) {
            return [
                'kind' => 'A',
                'message' => '入力内容に不備があります。今回の登録は全件中止されました。',
                'line_errors' => [],
            ];
        }

        $lineErrors = [];
        foreach ($lines as $row) {
            $lineId = $row['purchase_order_line_id'];
            $raw = (string) $row['qty_tan'];

            if (! is_numeric($raw) || ! QtyHelper::isValidTanStep((float) $raw)) {
                $lineErrors[$lineId] = '数量を、0.25反以上・0.25反刻みの数値で入力してください';
                continue;
            }

            $orderLine = PurchaseOrderLine::query()->find($lineId);
            if ($orderLine === null) {
                continue;
            }

            $limit = GreigeProductionProgress::forLine($orderLine)['unstarted_qty_tan'];
            $qty = (float) $raw;
            if ($qty > $limit) {
                $limitLabel = abs($limit - round($limit)) < 0.0001
                    ? (string) (int) round($limit)
                    : number_format($limit, QtyHelper::TAN_DECIMALS, '.', '');
                $lineErrors[$lineId] = $limitLabel.'反以下で入力してください。';
            }
        }

        if ($lineErrors !== []) {
            return [
                'kind' => 'A',
                'message' => '入力内容に不備があります。今回の登録は全件中止されました。',
                'line_errors' => $lineErrors,
            ];
        }

        // 数量まで通った。次は糸の確認（未実装）。$purchaseOrderId・$requestId・$lines を渡す呼び出しに置き換える。保存しない。ok にしない。
        unset($purchaseOrderId, $requestId, $lines);

        return [
            'kind' => 'A',
            'message' => '',
            'line_errors' => [],
        ];
    }
}
