<?php

namespace App\Models\Purchase;

use App\Models\Order\Order;
use App\Models\Master\Supplier;
use App\Models\Master\ShipTo;
use App\Support\Core\DemoData;
use App\Support\Purchase\GreigeProductionProgress;
use App\Support\Purchase\PurchaseOrderDisplay;
use App\Support\Purchase\PurchaseOrderLineDisplay;
use App\Support\Purchase\PurchaseOrderStages;
use App\Support\Purchase\PurchaseOrderStatus;
use App\Support\Purchase\PurchaseOrderType;
use App\Support\Qty\QtyHelper;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;

#[Fillable([
    'code',
    'type',
    'status',
    'supplier_id',
    'ship_to_id',
    'order_id',
    'order_date',
    'due_date',
    'arrival_memo',
])]
class PurchaseOrder extends Model
{
    protected function casts(): array
    {
        return [
            'supplier_id' => 'integer',
            'ship_to_id' => 'integer',
            'order_id' => 'integer',
            'order_date' => 'date',
            'due_date' => 'date',
        ];
    }

    /** @return BelongsTo<Supplier, $this> */
    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    /** @return BelongsTo<ShipTo, $this> */
    public function shipTo(): BelongsTo
    {
        return $this->belongsTo(ShipTo::class);
    }

    /** @return BelongsTo<Order, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /** @return HasMany<PurchaseOrderLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(PurchaseOrderLine::class)->orderBy('line_no');
    }

    public function primaryLine(): ?PurchaseOrderLine
    {
        return $this->lines->sortBy('line_no')->first();
    }

    public function receivedQty(): float
    {
        return match ((string) $this->type) {
            PurchaseOrderType::YARN => (float) $this->lines->sum(
                fn ($line) => (float) ($line->received_qty_kg ?? 0),
            ),
            default => (float) $this->lines->sum(
                fn ($line) => (float) ($line->received_qty_m ?? 0),
            ),
        };
    }

    public function orderedQty(): float
    {
        return match ((string) $this->type) {
            PurchaseOrderType::YARN => (float) $this->lines->sum(
                fn ($line) => (float) ($line->qty_kg ?? 0),
            ),
            default => (float) $this->lines->sum(
                fn ($line) => (float) ($line->qty_meters ?? 0),
            ),
        };
    }

    public function remainingQty(): float
    {
        return max(0.0, $this->orderedQty() - $this->receivedQty());
    }

    public function hasReceived(): bool
    {
        return $this->receivedQty() > 0;
    }

    public function hasRemaining(): bool
    {
        return $this->remainingQty() > 0;
    }

    public function manualStageValue(): string
    {
        $detail = $this->primaryLine();
        $raw = match ((string) $this->type) {
            PurchaseOrderType::GREIGE, PurchaseOrderType::PRODUCT => $detail?->stage,
            default => null,
        };

        return match ((string) $this->type) {
            PurchaseOrderType::PRODUCT => PurchaseOrderStages::normalizeProductManualStage($raw),
            PurchaseOrderType::GREIGE => PurchaseOrderStages::normalizeGreigeManualStage($raw) ?? '',
            default => '',
        };
    }

    public static function receivedQtyFor(int $poId, ?object $displayPo = null): float
    {
        if (Schema::hasTable('purchase_orders')) {
            $model = self::query()->with('lines')->find($poId);
            if ($model !== null) {
                return $model->receivedQty();
            }
        }

        if ($displayPo !== null) {
            return (float) ($displayPo->received ?? $displayPo->received_kg ?? 0);
        }

        return 0.0;
    }

    public static function remainingQtyFor(int $poId, ?object $displayPo = null): float
    {
        if (Schema::hasTable('purchase_orders')) {
            $model = self::query()->with('lines')->find($poId);
            if ($model !== null) {
                return $model->remainingQty();
            }
        }

        if ($displayPo !== null) {
            $ordered = match ($displayPo->type ?? PurchaseOrderType::PRODUCT) {
                PurchaseOrderType::YARN => (float) ($displayPo->qty_kg ?? $displayPo->qty ?? 0),
                default => (float) ($displayPo->qty_meters ?? $displayPo->qty ?? 0),
            };

            return max(0.0, $ordered - self::receivedQtyFor($poId, $displayPo));
        }

        return 0.0;
    }

    public static function hasReceivedFor(int $poId, ?object $displayPo = null): bool
    {
        return self::receivedQtyFor($poId, $displayPo) > 0;
    }

    public static function hasRemainingFor(int $poId, ?object $displayPo = null): bool
    {
        return self::remainingQtyFor($poId, $displayPo) > 0;
    }

    /** @return Collection<int, object> */
    public static function displayList(): Collection
    {
        return self::query()
            ->with([
                'supplier',
                'shipTo',
                'order.customer',
                'lines.material',
                'lines.greige',
                'lines.product.greige',
            ])
            ->orderByDesc('due_date')
            ->orderByDesc('id')
            ->get()
            ->map(fn (self $po) => $po->toDisplayObject());
    }

    public static function findForDisplay(int $id): ?object
    {
        $po = self::query()
            ->with([
                'supplier',
                'shipTo',
                'order.customer',
                'lines.material',
                'lines.greige',
                'lines.product.greige',
            ])
            ->find($id);

        return $po?->toDisplayObject();
    }

    /**
     * 発注1件を画面用の1行にする。品番は明細をまとめ、生機の進捗は発注全体の決まり役を載せる。
     *
     * 処理の流れ:
     * 1. 依頼先・納期など、発注ヘッダの共通項目を載せる
     * 2. 種別ごとに明細の品番配列・数量合計を載せる。sku は検索用の文字、skus は一覧の縦並び用
     * 3. 生機だけ forOrder の進捗名を載せる。工程ラベルは発注全体の PurchaseOrderDisplay
     *
     * @return object  発注1件分の表示行。skus は list<string>
     */
    public function toDisplayObject(): object
    {
        $type = $this->type;
        $status = $this->status ?? PurchaseOrderStatus::ORDERED;
        $detail = $this->primaryLine();

        $row = [
            'id' => $this->id,
            'code' => $this->code,
            'type' => $type,
            'type_label' => PurchaseOrderType::label($type),
            'status' => $status,
            'status_label' => PurchaseOrderStatus::label($type, $status),
            'supplier_id' => $this->supplier_id,
            'supplier' => $this->supplier?->name ?? '—',
            'supplier_type' => $this->supplier?->type,
            'ship_to_id' => $this->ship_to_id,
            'ship_to' => $this->shipTo?->name ?? '—',
            'ship_to_type' => $this->shipTo?->type,
            'order_date' => $this->order_date?->toDateString(),
            'due_date' => $this->due_date?->toDateString(),
            'eta' => $this->due_date?->toDateString(),
            'arrival_memo' => (string) ($this->arrival_memo ?? ''),
            'line_count' => $this->lines->count(),
        ];

        $row['order_id'] = $this->order_id;
        $row['order_code'] = $this->order?->code;
        $row['customer'] = $this->order?->customer?->name;

        if ($type !== PurchaseOrderType::YARN) {
            $row['remaining_tan'] = QtyHelper::roundReceivingTan(
                (float) $this->lines->sum(fn (PurchaseOrderLine $line) => $line->remainingTan())
            );
            $row['remaining_planned_meters'] = round(
                (float) $this->lines->sum(fn (PurchaseOrderLine $line) => $line->remainingPlannedMeters()),
                2
            );
        }

        if ($type === PurchaseOrderType::YARN) {
            $material = $detail?->material;
            $skus = $this->lineSkuList(fn ($line) => $line->material?->sku ?? '—');
            $row['skus'] = $skus;
            $row['material_id'] = $detail?->material_id;
            $row['sku'] = $this->summarizeSkus($skus);
            $row['product'] = $material?->name ?? '—';
            $row['unit'] = 'kg';
            $row['qty_kg'] = (float) $this->lines->sum(fn ($line) => (float) ($line->qty_kg ?? 0));
            $row['qty'] = $row['qty_kg'];
            $row['received_kg'] = (float) $this->lines->sum(fn ($line) => (float) ($line->received_qty_kg ?? 0));
            $row['received'] = $row['received_kg'];
        } elseif ($type === PurchaseOrderType::GREIGE) {
            $greige = $detail?->greige;
            $sku = $greige?->sku ?? '—';
            $skus = $this->lineSkuList(fn ($line) => $line->greige?->sku ?? '—');
            $row['skus'] = $skus;
            $row['greige_sku'] = $sku;
            $row['sku'] = $this->summarizeSkus($skus);
            $row['product'] = $greige?->name ?? '—';
            $row['unit'] = '反';
            $row['qty_tan'] = (float) $this->lines->sum(fn ($line) => (float) ($line->qty_tan ?? 0));
            $row['qty_meters'] = round(
                (float) $this->lines->sum(fn ($line) => $this->greigeOrderedMetersForLine($line)),
                2
            );
            $row['qty'] = $row['qty_meters'];
            $row['meters_per_tan'] = (int) ($detail?->meters_per_tan ?? DemoData::METERS_PER_TAN_GREIGE);
            $row['received'] = round((float) $this->lines->sum(fn ($line) => (float) ($line->received_qty_m ?? 0)), 2);
            $row['yarn_requirements'] = DemoData::greigeYarnRequirements($sku, $row['qty_meters']);
            $row['manual_stage'] = $this->manualStageValue()
                ?: PurchaseOrderStages::normalizeGreigeManualStage($detail?->stage);
            $row['finish_date'] = $detail?->finish_date?->toDateString()
                ?? $this->due_date?->toDateString();
            $qty = GreigeProductionProgress::forOrder($this);
            $row['production_progress'] = $qty['production_progress'];
            $row['receiving_progress'] = $qty['receiving_progress'];
        } else {
            $product = $detail?->product;
            $productId = (int) ($detail?->product_id ?? 0);
            $skus = $this->lineSkuList(fn ($line) => $line->product?->sku ?? '—');
            $row['skus'] = $skus;
            $row['product_id'] = $productId;
            $row['product'] = $product?->sku ?? '—';
            $row['sku'] = $this->summarizeSkus($skus);
            $row['unit'] = $product?->unit ?? '反';
            $row['qty_meters'] = round((float) $this->lines->sum(fn ($line) => (float) ($line->qty_meters ?? 0)), 2);
            $row['qty_tan'] = (float) $this->lines->sum(fn ($line) => (float) ($line->qty_tan ?? 0));
            if ($row['qty_tan'] <= 0 && $row['qty_meters'] > 0 && $productId > 0) {
                $row['qty_tan'] = QtyHelper::tanCount($row['qty_meters'], $productId);
            }
            if ($row['qty_meters'] <= 0 && $row['qty_tan'] > 0 && $productId > 0) {
                $row['qty_meters'] = QtyHelper::metersFromTan($row['qty_tan'], $productId);
            }
            $row['qty'] = $row['qty_meters'];
            $row['received'] = round((float) $this->lines->sum(fn ($line) => (float) ($line->received_qty_m ?? 0)), 2);
            $row['finish_date'] = $detail?->finish_date?->toDateString();
            $row['contact_date'] = $detail?->contact_date?->toDateString();
            $row['manual_stage'] = $this->manualStageValue()
                ?: PurchaseOrderStages::normalizeProductManualStage($detail?->stage);
        }

        $po = (object) $row;
        $row['stage'] = PurchaseOrderDisplay::label($po);
        $row['progress'] = PurchaseOrderDisplay::progressPercent($po);

        return (object) $row;
    }

    /** @return Collection<int, object> */
    public static function displayLineList(): Collection
    {
        return self::query()
            ->with([
                'supplier',
                'shipTo',
                'order.customer',
                'lines.material',
                'lines.greige',
                'lines.product.greige',
            ])
            ->orderByDesc('due_date')
            ->orderByDesc('id')
            ->get()
            ->flatMap(fn (self $po) => $po->toDisplayObjects())
            ->values();
    }

    /** @return list<object> */
    public function toDisplayObjects(): array
    {
        $lines = $this->lines->sortBy('line_no');
        if ($lines->isEmpty()) {
            return [$this->toDisplayObject()];
        }

        return $lines
            ->map(fn (PurchaseOrderLine $line) => $this->lineToDisplayObject($line))
            ->all();
    }

    /**
     * 発注一覧の1行（明細単位）を組み立てる。
     *
     * 処理の流れ:
     * 1. 発注ヘッダの表示行を土台にし、この明細の品番・数量を上書きする
     * 2. 工程ラベル（stage / line_stage）は今どおり PurchaseOrderLineDisplay。他画面用に残す
     * 3. 生機だけ、決まり役 forLine の進捗名を載せる。stage は置き換えない。足し算はしない
     *
     * @param  PurchaseOrderLine  $line  この行にする発注明細
     * @return object  一覧1行。生機は production_progress と receiving_progress を持つ
     */
    public function lineToDisplayObject(PurchaseOrderLine $line): object
    {
        $header = $this->toDisplayObject();
        $type = $this->type;
        $lineCount = $this->lines->count();

        $row = (array) $header;
        $row['purchase_order_line_id'] = $line->id;
        $row['line_no'] = $line->line_no;
        $row['line_count'] = $lineCount;

        if ($type === PurchaseOrderType::YARN) {
            $material = $line->material;
            $row['material_id'] = $line->material_id;
            $row['sku'] = $line->skuLabel();
            $row['product'] = $material?->name ?? '—';
            $row['unit'] = 'kg';
            $row['qty_kg'] = (float) ($line->qty_kg ?? 0);
            $row['qty'] = $row['qty_kg'];
            $row['received_kg'] = (float) ($line->received_qty_kg ?? 0);
            $row['received'] = $row['received_kg'];
        } elseif ($type === PurchaseOrderType::GREIGE) {
            $greigeSku = $line->greige?->sku ?? '—';
            $row['greige_sku'] = $greigeSku;
            $row['sku'] = $line->skuLabel();
            $row['product'] = $line->greige?->name ?? '—';
            $row['unit'] = '反';
            $row['qty_tan'] = (float) ($line->qty_tan ?? 0);
            $row['qty_meters'] = $this->greigeOrderedMetersForLine($line);
            $row['qty'] = $row['qty_meters'];
            $row['meters_per_tan'] = $line->metersPerTanValue();
            $row['remaining_tan'] = $line->remainingTan();
            $row['remaining_planned_meters'] = $line->remainingPlannedMeters();
            $row['received'] = (float) ($line->received_qty_m ?? 0);
            $row['yarn_requirements'] = DemoData::greigeYarnRequirements($greigeSku, $row['qty_meters']);
            $row['manual_stage'] = PurchaseOrderStages::normalizeGreigeManualStage($line->stage);
            $row['finish_date'] = $line->finish_date?->toDateString()
                ?? $this->due_date?->toDateString();
        } else {
            $productId = (int) ($line->product_id ?? 0);
            $row['product_id'] = $productId;
            $row['product'] = $line->product?->sku ?? '—';
            $row['sku'] = $line->skuLabel();
            $row['unit'] = $line->product?->unit ?? '反';
            $row['qty_meters'] = (float) ($line->qty_meters ?? 0);
            $row['qty_tan'] = (float) ($line->qty_tan ?? 0);
            if ($row['qty_tan'] <= 0 && $row['qty_meters'] > 0 && $productId > 0) {
                $row['qty_tan'] = QtyHelper::tanCount($row['qty_meters'], $productId);
            }
            if ($row['qty_meters'] <= 0 && $row['qty_tan'] > 0 && $productId > 0) {
                $row['qty_meters'] = QtyHelper::metersFromTan($row['qty_tan'], $productId);
            }
            $row['qty'] = $row['qty_meters'];
            $row['remaining_tan'] = $line->remainingTan();
            $row['remaining_planned_meters'] = $line->remainingPlannedMeters();
            $row['received'] = (float) ($line->received_qty_m ?? 0);
            $row['finish_date'] = $line->finish_date?->toDateString();
            $row['contact_date'] = $line->contact_date?->toDateString();
            $row['manual_stage'] = PurchaseOrderStages::normalizeProductManualStage($line->stage);
        }

        $lineStage = PurchaseOrderLineDisplay::label($this, $line);
        $row['stage'] = $lineStage;
        $row['line_stage'] = $lineStage;
        $row['progress'] = PurchaseOrderLineDisplay::progressPercent($this, $line);

        if ($type === PurchaseOrderType::GREIGE) {
            $qty = GreigeProductionProgress::forLine($line);
            $row['production_progress'] = $qty['production_progress'];
            $row['receiving_progress'] = $qty['receiving_progress'];
        }

        return (object) $row;
    }

    /** @return list<array<string, mixed>> */
    public function lineDisplayRows(): array
    {
        return $this->lines
            ->sortBy('line_no')
            ->map(fn (PurchaseOrderLine $line) => $line->toDisplayRow())
            ->values()
            ->all();
    }

    /**
     * 生機明細1行の発注mを返す。保存メートルが0なら、その明細の反数 × m/反で補う。
     *
     * 処理の流れ:
     * 1. 明細の qty_meters が 0 より大きければ、その値を小数第2位で返す
     * 2. 0 以下で qty_tan があるときは、その明細の meters_per_tan（無ければ生機の標準）で換算する
     * 3. 反数も無ければ 0.0 を返す。先頭品番の m/反では換算しない
     *
     * @param  PurchaseOrderLine  $line  生機の発注明細。qty_meters・qty_tan・meters_per_tan を読む
     * @return float  表示用の発注m。換算できないときは 0.0
     */
    private function greigeOrderedMetersForLine(PurchaseOrderLine $line): float
    {
        $meters = (float) ($line->qty_meters ?? 0);
        if ($meters > 0) {
            return round($meters, 2);
        }

        $qtyTan = (float) ($line->qty_tan ?? 0);
        if ($qtyTan <= 0) {
            return 0.0;
        }

        $perTan = (int) ($line->meters_per_tan ?? DemoData::METERS_PER_TAN_GREIGE);

        return round($qtyTan * $perTan, 2);
    }

    /**
     * 明細から品番を集め、空と「—」を除いて重複なしで返す。
     *
     * @param  callable(PurchaseOrderLine): string  $skuResolver  明細1行から品番を取る
     * @return list<string>  行番号順。無いときは空
     */
    private function lineSkuList(callable $skuResolver): array
    {
        return $this->lines
            ->map($skuResolver)
            ->filter(fn ($sku) => $sku !== '' && $sku !== '—')
            ->unique()
            ->values()
            ->all();
    }

    /**
     * 品番配列を検索・data-sku 用の1本の文字にする。
     *
     * @param  list<string>  $skus  lineSkuList の結果
     * @return string  1件ならその品番。複数はカンマ区切り。無ければ —
     */
    private function summarizeSkus(array $skus): string
    {
        if ($skus === []) {
            return '—';
        }

        if (count($skus) === 1) {
            return (string) $skus[0];
        }

        return implode(', ', $skus);
    }

    /** 受注画面の「発注紐づけ」用。製品発注のみ product_id を返す */
    public function productIdForLink(): ?int
    {
        if ($this->type !== PurchaseOrderType::PRODUCT) {
            return null;
        }

        $line = $this->relationLoaded('lines')
            ? $this->primaryLine()
            : $this->lines()->orderBy('line_no')->first();

        return $line?->product_id ? (int) $line->product_id : null;
    }

    public static function linkToOrder(int $purchaseOrderId, int $orderId): void
    {
        self::query()
            ->whereKey($purchaseOrderId)
            ->update(['order_id' => $orderId]);
    }
}
