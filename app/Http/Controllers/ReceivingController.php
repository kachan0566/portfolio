<?php

namespace App\Http\Controllers;

use App\Models\Purchase\PurchaseOrder;
use App\Models\Purchase\PurchaseOrderLine;
use App\Http\Requests\StoreReceivingRequest;
use App\Services\Fabric\TanRollRecorder;
use App\Services\Receiving\ReceivingRegistrar;
use App\Support\Core\DemoData;
use App\Support\Qty\FabricQuantity;
use App\Support\Master\ListSearch;
use App\Support\Purchase\GreigeProductionProgress;
use App\Support\Purchase\PurchaseOrderStatus;
use App\Support\Purchase\PurchaseOrderType;
use App\Support\Qty\QtyHelper;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\View\View;

/**
 * 入荷実績の一覧表示と発注に対する入荷登録を処理する。
 */
class ReceivingController extends Controller
{
    /**
     * 入荷一覧を検索・絞り込みして表示する。
     *
     * @param  Request  $request  一覧の検索クエリ
     * @return View  receivings.index
     */
    public function index(Request $request): View
    {
        $search = ListSearch::params($request);
        $receivings = ListSearch::filter(DemoData::receivings(), $search, [
            'code_fields' => ['code', 'po_code'],
            'date_field' => 'date',
        ]);

        return view('receivings.index', [
            'receivings' => $receivings,
            'search' => $search,
        ]);
    }

    /**
     * 種別ごとの入荷待ち発注から入荷登録フォームを表示する。
     *
     * 処理の流れ:
     * 1. 種別が糸／製品なら、今どおり残数がある発注だけ出す
     * 2. 生機なら決まり役 forOrder の入荷可能が 0 より大きい発注だけ出す。発注残は使わない
     * 3. 明細 JSON を渡し、画面を返す。GET では発注を止めず、表にも書かない
     *
     * @param  Request  $request  type クエリ（糸／生機／製品）
     * @return View  receivings.create
     */
    public function create(Request $request): View
    {
        $type = (string) $request->query('type', PurchaseOrderType::PRODUCT);
        if (! in_array($type, PurchaseOrderType::all(), true)) {
            $type = PurchaseOrderType::PRODUCT;
        }

        $pending = DemoData::purchaseOrders()
            ->filter(fn ($po) => ($po->type ?? '') === $type)
            ->filter(fn ($po) => PurchaseOrderStatus::isActive($po->status ?? ''))
            ->filter(function ($po) use ($type) {
                if ($type === PurchaseOrderType::YARN) {
                    return PurchaseOrder::remainingQtyFor((int) $po->id, $po) > 0;
                }
                if ($type === PurchaseOrderType::GREIGE) {
                    return true;
                }

                return (float) ($po->remaining_tan ?? 0) > 0;
            })
            ->values();

        if ($type === PurchaseOrderType::GREIGE) {
            $pending = $this->greigePendingWithReceivable($pending);
        }

        $poLinesJson = $this->pendingPoLinesJson($type, $pending);

        return view('receivings.create', [
            'type' => $type,
            'pending' => $pending,
            'poLinesJson' => $poLinesJson,
        ]);
    }

    /**
     * 入荷入力を正規化し、ReceivingRegistrar で登録する。
     *
     * 処理の流れ:
     * 1. FormRequest が許可外を拒否したあと、発注を ID で1件読む。全件は読まない。無ければ同じ入荷画面へ戻す
     * 2. 明細を今どおりそろえる。0 件なら同じ入荷画面へ戻す。追加入荷可能は見ない。複数明細もこの発注の entries として渡す
     * 3. 本体 register を呼ぶ。成功なら入荷一覧へ、message を載せる
     * 4. 本体が InvalidArgumentException を投げたら、同じ入荷画面の赤い枠にその文言を出す。A／B／D にはしない
     *
     * @param  StoreReceivingRequest  $request  許可済みの POST。po_id・日付・明細 entries（または旧形式）
     * @return RedirectResponse  成功は receivings.index。失敗は create
     */
    public function store(StoreReceivingRequest $request): RedirectResponse
    {
        $poId = (int) $request->input('po_id');
        $date = (string) $request->input('date', date('Y-m-d'));

        $po = PurchaseOrder::query()->find($poId);
        if ($po === null) {
            return redirect()->route('receivings.create', ['type' => $request->input('type')])
                ->with('error', '発注が見つかりません。');
        }

        $poType = (string) ($po->type ?? PurchaseOrderType::PRODUCT);
        $entries = $this->normalizeEntries($request, $poType, $poId);

        if ($entries === []) {
            return redirect()->route('receivings.create', ['type' => $poType])
                ->with('error', '入荷する明細行を1行以上選択し、数量を正しく入力してください。');
        }

        try {
            $result = ReceivingRegistrar::register($poId, $date, $poType, $entries);
        } catch (\InvalidArgumentException $e) {
            return redirect()->route('receivings.create', ['type' => $poType])
                ->with('error', $e->getMessage());
        }

        return redirect()->route('receivings.index')->with('success', $result['message']);
    }

    /**
     * リクエストを ReceivingRegistrar 向けの入荷明細配列に正規化する。
     *
     * @param  Request  $request  entries または旧単一行形式
     * @param  string  $poType  発注種別
     * @param  int  $poId  発注 ID
     * @return list<array{
     *   purchase_order_line_id: int,
     *   qty_kg?: float,
     *   qty_tan?: float,
     *   qty_meters?: int,
     *   roll_lines?: list<array{tan_qty: float, actual_qty_m: float}>
     * }>
     */
    private function normalizeEntries(Request $request, string $poType, int $poId): array
    {
        $rawEntries = $request->input('entries');
        if (is_array($rawEntries) && $rawEntries !== []) {
            return $this->normalizeMultiLineEntries($poType, $poId, $rawEntries);
        }

        return $this->normalizeLegacySingleEntry($request, $poType, $poId);
    }

    /**
     * 複数明細の entries 配列を検証・正規化する。
     *
     * @param  string  $poType  発注種別
     * @param  int  $poId  発注 ID
     * @param  array<int, mixed>  $rawEntries  entries の生配列
     * @return list<array<string, mixed>>
     */
    private function normalizeMultiLineEntries( string $poType, int $poId, array $rawEntries): array
    {
        $entries = [];

        foreach ($rawEntries as $row) {
            if (! is_array($row) || empty($row['selected'])) {
                continue;
            }

            $poLineId = (int) ($row['po_line_id'] ?? 0);
            if ($poLineId <= 0) {
                continue;
            }

            $poLine = PurchaseOrderLine::query()
                ->with(['purchaseOrder', 'greige', 'product'])
                ->where('purchase_order_id', $poId)
                ->find($poLineId);
            if ($poLine === null) {
                continue;
            }

            if ($poType === PurchaseOrderType::YARN) {
                $remaining = $poLine->remainingQty();
                $qty = round((float) ($row['qty_kg'] ?? 0), 2);
                if ($qty <= 0 || $qty > $remaining + 0.001) {
                    continue;
                }
                $entries[] = [
                    'purchase_order_line_id' => $poLineId,
                    'qty_kg' => $qty,
                ];
            } else {
                $productId = $poType === PurchaseOrderType::PRODUCT ? (int) ($poLine?->product_id ?? 0) : null;
                $greigeSku = $poType === PurchaseOrderType::GREIGE
                    ? (string) ($poLine?->greige?->sku ?? '')
                    : null;
                $rawQtyTan = (float) ($row['qty_tan'] ?? 0);
                if (! QtyHelper::isValidTanStep($rawQtyTan)) {
                    continue;
                }

                $resolved = FabricQuantity::resolve(
                    $rawQtyTan,
                    $row['qty_meters'] ?? null,
                    $productId,
                    $poType === PurchaseOrderType::GREIGE,
                    $greigeSku,
                    FabricQuantity::CONTEXT_RECEIVING,
                );
                $qty = $resolved->qty_meters;
                $qtyTan = $resolved->qty_tan;

                if ($qtyTan <= 0 || $qty <= 0 || ! QtyHelper::isValidReceivingTanStep($qtyTan)) {
                    continue;
                }

                if ($qtyTan > $poLine->remainingTan() + 0.001) {
                    continue;
                }

                $rollLines = $this->normalizeRollLines($row['rolls'] ?? [], $qtyTan, $qty);
                if ($rollLines === []) {
                    continue;
                }

                $entries[] = [
                    'purchase_order_line_id' => $poLineId,
                    'qty_tan' => $qtyTan,
                    'qty_meters' => $qty,
                    'roll_lines' => $rollLines,
                ];
            }
        }

        return $entries;
    }

    /**
     * 旧形式（単一数量・rolls）の入荷入力を1明細に正規化する。
     *
     * @param  Request  $request  qty／qty_tan・rolls など
     * @param  string  $poType  発注種別
     * @param  int  $poId  発注 ID
     * @return list<array<string, mixed>>
     */
    private function normalizeLegacySingleEntry(Request $request, string $poType, int $poId): array
    {
        $poLineId = $this->resolveLegacyPoLineId($poId);
        $poLine = PurchaseOrderLine::query()
            ->with(['purchaseOrder', 'greige', 'product'])
            ->find($poLineId);
        if ($poLine === null) {
            return [];
        }

        if ($poType === PurchaseOrderType::YARN) {
            $remaining = $poLine->remainingQty();
            $qty = round((float) $request->input('qty'), 2);
            if ($qty <= 0 || $qty > $remaining + 0.001) {
                return [];
            }

            return [[
                'purchase_order_line_id' => $poLineId,
                'qty_kg' => $qty,
            ]];
        }

        $productId = $poType === PurchaseOrderType::PRODUCT ? (int) $poLine->product_id : null;
        $greigeSku = $poType === PurchaseOrderType::GREIGE
            ? (string) ($poLine->greige?->sku ?? '')
            : null;
        $rawQtyTan = (float) $request->input('qty_tan');
        if (! QtyHelper::isValidTanStep($rawQtyTan)) {
            return [];
        }

        $resolved = FabricQuantity::resolve(
            $rawQtyTan,
            $request->input('qty_meters', $request->input('qty')),
            $productId,
            $poType === PurchaseOrderType::GREIGE,
            $greigeSku,
            FabricQuantity::CONTEXT_RECEIVING,
        );
        $qty = $resolved->qty_meters;
        $qtyTan = $resolved->qty_tan;

        if ($qtyTan <= 0 || $qty <= 0 || ! QtyHelper::isValidReceivingTanStep($qtyTan)) {
            return [];
        }

        if ($qtyTan > $poLine->remainingTan() + 0.001) {
            return [];
        }

        $rollLines = $this->normalizeRollLines($request->input('rolls', []), $qtyTan, $qty);
        if ($rollLines === []) {
            return [];
        }

        return [[
            'purchase_order_line_id' => $poLineId,
            'qty_tan' => $qtyTan,
            'qty_meters' => $qty,
            'roll_lines' => $rollLines,
        ]];
    }

    /**
     * 旧形式入荷用に発注の先頭明細行 ID を返す。
     *
     * @param  int  $poId  発注 ID
     * @return int  purchase_order_lines.id（無ければ 0）
     */
    private function resolveLegacyPoLineId(int $poId): int
    {
        $line = PurchaseOrder::query()->with('lines')->find($poId)?->lines->sortBy('line_no')->first();

        return (int) ($line?->id ?? 0);
    }

    /**
     * 反ロール入力行を検証し、0.25反刻みの roll_lines に正規化する。
     *
     * @param  mixed  $rollsInput  反数・実測m の入力行配列
     * @param  float  $headerTan  明細ヘッダの反数
     * @param  float  $totalMeters  明細ヘッダの実測 m
     * @return list<array{tan_qty: float, actual_qty_m: float}>
     */
    private function normalizeRollLines(mixed $rollsInput, float $headerTan, float $totalMeters): array
    {
        if (! is_array($rollsInput) || $rollsInput === []) {
            return TanRollRecorder::defaultRollLines($headerTan, $totalMeters);
        }

        $lines = [];
        $tanSum = 0.0;

        foreach ($rollsInput as $row) {
            if (! is_array($row)) {
                continue;
            }
            $rawTanQty = (float) ($row['tan_qty'] ?? 0);
            if (! QtyHelper::isValidTanStep($rawTanQty)) {
                continue;
            }

            $tanQty = QtyHelper::roundTan($rawTanQty);
            $actualM = round((float) ($row['actual_qty_m'] ?? 0), 2);
            if ($tanQty <= 0 || $actualM <= 0) {
                continue;
            }
            $lines[] = ['tan_qty' => $tanQty, 'actual_qty_m' => $actualM];
            $tanSum += $tanQty;
        }

        if ($lines === []) {
            return [];
        }

        if (abs($tanSum - QtyHelper::roundReceivingTan($headerTan)) > 0.01) {
            return [];
        }

        return $lines;
    }

    /**
     * 生機の待ち一覧を、決まり役 forOrder の入荷可能が正の発注だけにする。
     *
     * 処理の流れ:
     * 1. 待ち候補の発注を表から読む（GET では止めない）
     * 2. forOrder の in_progress_qty_tan を receivable_qty_tan として付ける
     * 3. 0 より大きい発注だけ残す。足し算は決まり役に任せ、ここではしない
     *
     * @param  Collection<int, object>  $pending  種別と状態で絞った生機の表示用発注
     * @return Collection<int, object>  入荷可能が正の発注。receivable_qty_tan 付き
     */
    private function greigePendingWithReceivable(Collection $pending): Collection
    {
        $models = PurchaseOrder::query()
            ->with('lines')
            ->whereIn('id', $pending->pluck('id')->all())
            ->get()
            ->keyBy('id');

        return $pending
            ->filter(function ($po) use ($models) {
                $model = $models->get((int) $po->id);
                if ($model === null) {
                    return false;
                }

                $receivableQtyTan = GreigeProductionProgress::forOrder($model)['in_progress_qty_tan'];
                $po->receivable_qty_tan = $receivableQtyTan;

                return $receivableQtyTan > 0;
            })
            ->values();
    }

    /**
     * 入荷候補発注ごとの残明細メタを JSON 文字列で返す。
     *
     * 生機は決まり役 forLine の入荷可能を remaining_tan に載せる。0 反の行も残し、画面で選べなくする。
     * 糸・製品は今どおり残数が正の行だけ出す。
     *
     * @param  string  $type  発注種別
     * @param  Collection<int, object>  $pending  未入荷残のある発注行
     * @return string  po_id => 明細メタ配列 の JSON
     */
    private function pendingPoLinesJson(string $type, $pending): string
    {
        $map = [];
        foreach ($pending as $po) {
            $model = PurchaseOrder::query()
                ->with(['lines.material', 'lines.greige', 'lines.product'])
                ->find((int) $po->id);
            if ($model === null) {
                continue;
            }

            $isGreige = $type === PurchaseOrderType::GREIGE;
            $lines = $model->lines
                ->sortBy('line_no')
                ->map(function ($line) use ($isGreige) {
                    $meta = $line->toReceivingMeta();
                    if (! $isGreige) {
                        return $meta;
                    }

                    $inProgressQtyTan = GreigeProductionProgress::forLine($line)['in_progress_qty_tan'];
                    $meta['remaining_tan'] = $inProgressQtyTan;
                    $meta['selectable'] = $inProgressQtyTan > 0;

                    return $meta;
                })
                ->filter(function ($meta) use ($type, $isGreige) {
                    if ($isGreige) {
                        return true;
                    }

                    return $type === PurchaseOrderType::YARN
                        ? ($meta['remaining'] ?? 0) > 0
                        : ($meta['remaining_tan'] ?? 0) > 0;
                })
                ->values()
                ->all();

            if ($lines !== []) {
                $map[(int) $po->id] = $lines;
            }
        }

        return json_encode($map, JSON_UNESCAPED_UNICODE);
    }
}
