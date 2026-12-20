<?php

namespace App\Services\Receiving;

use App\Models\Purchase\GreigeProductionStartLine;
use App\Models\Purchase\PurchaseOrder;
use App\Models\Purchase\PurchaseOrderLine;
use App\Models\Receiving\Receiving;
use App\Models\Receiving\ReceivingLine;
use App\Services\Fabric\TanRollRecorder;
use App\Services\Yarn\YarnStockMovementRecorder;
use App\Support\Core\DemoData;
use App\Support\Purchase\GreigeProductionProgress;
use App\Support\Purchase\PurchaseOrderType;
use App\Support\Qty\QtyHelper;
use App\Support\Inventory\StockAllocation;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Throwable;

/**
 * 入荷実績の登録と在庫反映の共通入口。
 *
 * 呼び出し元: ReceivingController（Blade 手入力）、将来の工場向け API コントローラー。
 * 生機のときは、書く前に開始実績の有無と追加入荷可能を見る。糸・製品はその判定に入らない。
 * 設計メモ: memo/integration/factory-receiving.md
 */
class ReceivingRegistrar
{
    /**
     * 入荷を登録する。生機は書く前に開始実績と追加入荷可能を見る。
     *
     * @param  int  $poId  発注 ID
     * @param  string  $date  入荷日
     * @param  string  $poType  糸／生機／製品。発注の種別と一致させる
     * @param  list<array{
     *   purchase_order_line_id: int,
     *   qty_kg?: float,
     *   qty_tan?: float,
     *   qty_meters?: int,
     *   roll_lines?: list<array{tan_qty: float, actual_qty_m: float}>
     * }>  $entries  選んだ明細。空のときは旧形式の数量引数を使う
     * @param  float  $qtyKg  旧形式の糸kg
     * @param  float  $qtyTan  旧形式の反数
     * @param  int  $qtyMeters  旧形式の実測m
     * @param  list<array{tan_qty: float, actual_qty_m: float}>  $rollLines  旧形式の反行
     * @return array{code: string, message: string, converted: list<array<string, mixed>>}  成功時の案内
     *
     * @throws InvalidArgumentException  対象外・入力不備・生機の開始なし・上限超過・生機の反映失敗
     */
    public static function register(
        int $poId,
        string $date,
        string $poType,
        array $entries = [],
        // Legacy single-line parameters (backward compatible)
        float $qtyKg = 0,
        float $qtyTan = 0,
        int $qtyMeters = 0,
        array $rollLines = [],
    ): array {
        if ($entries === [] && ($qtyKg > 0 || $qtyTan > 0 || $qtyMeters > 0 || $rollLines !== [])) {
            $poLine = PurchaseOrderLine::query()
                ->where('purchase_order_id', $poId)
                ->orderBy('line_no')
                ->first();
            if ($poLine === null) {
                throw new InvalidArgumentException('発注明細が見つかりません。');
            }

            $entry = ['purchase_order_line_id' => $poLine->id];
            if ($poType === PurchaseOrderType::YARN) {
                $entry['qty_kg'] = $qtyKg;
            } else {
                $entry['qty_tan'] = $qtyTan;
                $entry['qty_meters'] = $qtyMeters;
                $entry['roll_lines'] = $rollLines;
            }
            $entries = [$entry];
        }

        if ($entries === []) {
            throw new InvalidArgumentException('入荷明細が指定されていません。');
        }

        return DB::transaction(function () use ($poId, $date, $poType, $entries) {
            $po = PurchaseOrder::query()
                ->with(['lines.material', 'lines.greige', 'lines.product', 'supplier'])
                ->lockForUpdate()
                ->findOrFail($poId);

            if ((string) $po->type !== $poType) {
                throw new InvalidArgumentException('発注種別が一致しません。');
            }

            $poLineIds = $po->lines->pluck('id')->all();
            foreach ($entries as $entry) {
                $lineId = (int) ($entry['purchase_order_line_id'] ?? 0);
                if (! in_array($lineId, $poLineIds, true)) {
                    throw new InvalidArgumentException('発注明細がこの発注に属していません。');
                }
            }

            if ($poType === PurchaseOrderType::GREIGE) {
                self::assertGreigeEntriesCanBeReceived($po, $entries);
            }

            try {
                return self::persistReceiving($po, $poId, $date, $poType, $entries);
            } catch (InvalidArgumentException $e) {
                throw $e;
            } catch (Throwable $e) {
                if ($poType === PurchaseOrderType::GREIGE) {
                    throw new InvalidArgumentException(
                        '登録できませんでした。内容は変わっていません。もう一度「入荷を登録」を押してください。',
                        0,
                        $e,
                    );
                }
                throw $e;
            }
        });
    }

    /**
     * 生機の選んだ明細が、登録時点の入荷として認められるかを見る。表には書かない。
     *
     * 処理の流れ:
     * 1. 同じ明細 ID が2行以上なら止める。合算しない
     * 2. 各明細に開始実績の行があるか。1件でも無ければ止める
     * 3. 今回入荷が forLine の入荷可能以下か。超えた行があれば全体を止める
     *
     * @param  PurchaseOrder  $po  止めたあとの生機発注。明細と生機マスタを読む
     * @param  list<array{purchase_order_line_id: int, qty_tan?: float}>  $entries  選んだ行
     * @return void  通ったときは何もしない
     *
     * @throws InvalidArgumentException  重複・開始なし・上限超過
     */
    private static function assertGreigeEntriesCanBeReceived(PurchaseOrder $po, array $entries): void
    {
        $lineIds = [];
        foreach ($entries as $entry) {
            $lineIds[] = (int) $entry['purchase_order_line_id'];
        }
        if (count($lineIds) !== count(array_unique($lineIds))) {
            throw new InvalidArgumentException('同じ明細を2行以上指定しないでください。');
        }

        foreach ($entries as $entry) {
            $lineId = (int) $entry['purchase_order_line_id'];
            $hasStart = GreigeProductionStartLine::query()
                ->where('purchase_order_line_id', $lineId)
                ->exists();
            if (! $hasStart) {
                throw new InvalidArgumentException('開始していない明細は入荷できません。');
            }
        }

        $overLimits = [];
        foreach ($entries as $entry) {
            $lineId = (int) $entry['purchase_order_line_id'];
            $poLine = $po->lines->firstWhere('id', $lineId);
            if ($poLine === null) {
                continue;
            }

            $limit = GreigeProductionProgress::forLine($poLine)['in_progress_qty_tan'];
            $qtyTan = (float) ($entry['qty_tan'] ?? 0);
            if ($qtyTan > $limit) {
                $overLimits[] = ['line' => $poLine, 'limit' => $limit];
            }
        }

        if ($overLimits === []) {
            return;
        }

        if (count($overLimits) === 1) {
            throw new InvalidArgumentException(
                self::formatReceivableTanLabel($overLimits[0]['limit']).'反以下で入力してください。'
            );
        }

        $messages = [];
        foreach ($overLimits as $overLimit) {
            $messages[] = self::greigeOverLimitMessage($overLimit['line'], $overLimit['limit']);
        }

        throw new InvalidArgumentException(implode(' ', $messages));
    }

    /**
     * 上限超過の1行分の案内を返す。複数行のときに品番を付ける。
     *
     * @param  PurchaseOrderLine  $poLine  超過した発注明細。品番の表示に使う
     * @param  float  $limit  その明細の追加入荷可能（反）
     * @return string  「（品番）N反以下で入力してください。」
     */
    private static function greigeOverLimitMessage(PurchaseOrderLine $poLine, float $limit): string
    {
        $sku = (string) ($poLine->greige?->sku ?? '—');

        return '（'.$sku.'）'.self::formatReceivableTanLabel($limit).'反以下で入力してください。';
    }

    /**
     * 追加入荷可能の反数を、案内用の数字にする。
     *
     * 整数に見える値は桁を付けない。それ以外は小数第2位にする。
     *
     * @param  float  $qtyTan  追加入荷可能（反）
     * @return string  案内に載せる数字
     */
    private static function formatReceivableTanLabel(float $qtyTan): string
    {
        if (abs($qtyTan - round($qtyTan)) < 0.0001) {
            return (string) (int) round($qtyTan);
        }

        return number_format($qtyTan, QtyHelper::TAN_DECIMALS, '.', '');
    }

    /**
     * 入荷1回と明細・反を書き、累計入荷の控えを足す。
     *
     * 生機では糸の増減と引当は呼ばない。呼び出し前に生機の判定は済んでいる。
     *
     * @param  PurchaseOrder  $po  止めた発注。明細の品番マスタ付き
     * @param  int  $poId  発注 ID。反の記録が発注を指すのに使う
     * @param  string  $date  入荷日
     * @param  string  $poType  糸／生機／製品
     * @param  list<array<string, mixed>>  $entries  選んだ行
     * @return array{code: string, message: string, converted: list<array<string, mixed>>}  成功時の案内
     *
     * @throws InvalidArgumentException  明細が読めないとき
     */
    private static function persistReceiving(
        PurchaseOrder $po,
        int $poId,
        string $date,
        string $poType,
        array $entries,
    ): array {
            $code = self::nextCode();
            $receiving = Receiving::query()->create([
                'code' => $code,
                'received_date' => $date,
            ]);

            $converted = [];
            $lineNo = 0;
            $totalProductMeters = 0;

            foreach ($entries as $entry) {
                $lineNo++;
                $poLine = $po->lines->firstWhere('id', (int) $entry['purchase_order_line_id']);
                if ($poLine === null) {
                    throw new InvalidArgumentException('発注明細が見つかりません。');
                }

                $receivingLine = ReceivingLine::query()->create([
                    'receiving_id' => $receiving->id,
                    'purchase_order_line_id' => $poLine->id,
                    'line_no' => $lineNo,
                ]);

                if ($poType === PurchaseOrderType::YARN) {
                    $qtyKg = round((float) ($entry['qty_kg'] ?? 0), 3);
                    YarnStockMovementRecorder::recordYarnReceiving(
                        $receivingLine,
                        (int) $poLine->material_id,
                        $qtyKg,
                        $date,
                        "入荷 {$code}",
                    );
                    ReceivingLineTotals::sync($receivingLine->fresh());
                } elseif ($poType === PurchaseOrderType::GREIGE) {
                    $greigeSku = (string) ($poLine->greige?->sku ?? '');
                    $rollLines = (array) ($entry['roll_lines'] ?? []);
                    TanRollRecorder::recordWeavingFromLines(
                        $poId,
                        $greigeSku,
                        $rollLines,
                        $date,
                        $receiving->id,
                        $receivingLine->id,
                    );
                    ReceivingLineTotals::sync($receivingLine->fresh());
                } else {
                    $rollLines = (array) ($entry['roll_lines'] ?? []);
                    TanRollRecorder::recordProductReceivingFromLines(
                        $poId,
                        (int) $poLine->product_id,
                        $rollLines,
                        $date,
                        $receiving->id,
                        $receivingLine->id,
                    );
                    ReceivingLineTotals::sync($receivingLine->fresh());
                    $totalProductMeters += (float) ($receivingLine->fresh()->qty_m ?? 0);
                }

                PurchaseOrderLineReceiver::syncFromReceivingLine($receivingLine->fresh());
            }

            $message = "入荷 {$code} を登録しました。（明細 {$lineNo} 行）";

            if ($poType === PurchaseOrderType::PRODUCT && $totalProductMeters > 0) {
                $converted = StockAllocation::convertOnReceiving($poId, $totalProductMeters, $code);
                $message = "入荷 {$code} を登録し、製品在庫を {$totalProductMeters}m 増加しました。（明細 {$lineNo} 行）";
                if ($converted !== []) {
                    $details = collect($converted)->map(function ($c) {
                        $order = DemoData::orders()->firstWhere('id', $c['order_id']);

                        return ($order?->code ?? '#'.$c['order_id'])." {$c['qty']}m";
                    })->implode('、');
                    $message .= " 発注引当から現在庫引当へ自動変換: {$details}";
                }
            } elseif ($poType === PurchaseOrderType::YARN) {
                $totalKg = (float) ReceivingLine::query()
                    ->where('receiving_id', $receiving->id)
                    ->sum('qty_kg');
                $message = "入荷 {$code} を登録しました。（明細 {$lineNo} 行・織工場入荷 ".number_format($totalKg, 2).' kg）';
            } elseif ($poType === PurchaseOrderType::GREIGE) {
                $lines = ReceivingLine::query()->where('receiving_id', $receiving->id)->get();
                $tan = (float) $lines->sum(fn ($row) => (float) $row->qty_tan);
                $meters = round((float) $lines->sum(fn ($row) => (float) $row->qty_m), 2);
                $message = "入荷 {$code} を登録し、染工場の生機在庫を {$tan}反（実測 ".QtyHelper::formatMeters($meters)."m）増加しました。（明細 {$lineNo} 行）";
            }

        return [
            'code' => $code,
            'message' => $message,
            'converted' => $converted,
        ];
    }

    /**
     * 次の入荷番号を返す。
     *
     * @return string  RC-日付-連番
     */
    private static function nextCode(): string
    {
        $seq = Receiving::query()->count() + 1;

        return 'RC-'.date('ymd').'-'.str_pad((string) $seq, 3, '0', STR_PAD_LEFT);
    }
}
