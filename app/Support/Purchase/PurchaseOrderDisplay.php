<?php

namespace App\Support\Purchase;

use App\Models\Purchase\PurchaseOrder;
use Illuminate\Support\Facades\Schema;

/**
 * 発注の画面表示用ラベル（status と工程を1つにまとめる）。
 */
class PurchaseOrderDisplay
{
    public static function label(object $po): string
    {
        $status = (string) ($po->status ?? PurchaseOrderStatus::ORDERED);

        if ($status === PurchaseOrderStatus::CANCELLED) {
            return PurchaseOrderStages::LABEL_CANCELLED;
        }

        if ($status === PurchaseOrderStatus::DRAFT) {
            return PurchaseOrderStages::LABEL_DRAFT;
        }

        if ($status === PurchaseOrderStatus::RECEIVED) {
            return PurchaseOrderStages::LABEL_RECEIVED;
        }

        $base = self::resolveBaseStage($po);

        if (self::isPartial($po)) {
            return $base.PurchaseOrderStages::PARTIAL_SUFFIX;
        }

        return $base;
    }

    public static function baseStage(object $po): string
    {
        $status = (string) ($po->status ?? PurchaseOrderStatus::ORDERED);
        if (in_array($status, [PurchaseOrderStatus::CANCELLED, PurchaseOrderStatus::DRAFT, PurchaseOrderStatus::RECEIVED], true)) {
            return self::label($po);
        }

        return self::resolveBaseStage($po);
    }

    public static function isPartial(object $po): bool
    {
        $status = (string) ($po->status ?? '');
        if ($status === PurchaseOrderStatus::PARTIAL) {
            return true;
        }

        $poId = (int) ($po->id ?? 0);
        $ordered = \App\Support\Core\DemoData::purchaseOrderOrderedQty($po);
        $received = PurchaseOrder::receivedQtyFor($poId, $po);

        return $ordered > 0 && $received > 0 && $received + 0.001 < $ordered;
    }

    public static function progressPercent(object $po): int
    {
        $status = (string) ($po->status ?? '');
        if ($status === PurchaseOrderStatus::RECEIVED) {
            return 100;
        }
        if ($status === PurchaseOrderStatus::CANCELLED) {
            return 0;
        }
        if ($status === PurchaseOrderStatus::DRAFT) {
            return 10;
        }

        $type = (string) ($po->type ?? PurchaseOrderType::PRODUCT);

        return PurchaseOrderStages::progressPercent($type, self::resolveBaseStage($po));
    }

    /**
     * 在庫一覧・仕入先詳細など、今の工程ラベル用の検索候補を返す。
     *
     * 発注一覧は purchaseIndexFilterOptions を使う。生機の進捗名はここには載せない。
     *
     * @return array<string, string>  選択肢の値 => 表示名
     */
    public static function filterOptions(): array
    {
        $options = [
            PurchaseOrderStages::LABEL_DRAFT => PurchaseOrderStages::LABEL_DRAFT,
            PurchaseOrderStages::LABEL_CANCELLED => PurchaseOrderStages::LABEL_CANCELLED,
            PurchaseOrderStages::LABEL_RECEIVED => PurchaseOrderStages::LABEL_RECEIVED,
        ];

        foreach (PurchaseOrderType::all() as $type) {
            foreach (PurchaseOrderStages::labelsFor($type) as $label) {
                $options[$label] = $label;
                $partial = $label.PurchaseOrderStages::PARTIAL_SUFFIX;
                $options[$partial] = $partial;
            }
        }

        return $options;
    }

    /**
     * 発注一覧の工程／進捗検索の候補を返す。
     *
     * 下書き・キャンセルと、生機の6つの進捗名を先に置く。織編機投入済は入れない。
     * 糸・製品は今の工程名（一部入荷の接尾辞つきを含む）。入荷完了は糸・製品の全量入荷用に残す。
     *
     * @return array<string, string>  選択肢の値 => 表示名
     */
    public static function purchaseIndexFilterOptions(): array
    {
        $options = [
            PurchaseOrderStages::LABEL_DRAFT => PurchaseOrderStages::LABEL_DRAFT,
            PurchaseOrderStages::LABEL_CANCELLED => PurchaseOrderStages::LABEL_CANCELLED,
            GreigeProductionProgress::PRODUCTION_ORDERED => GreigeProductionProgress::PRODUCTION_ORDERED,
            GreigeProductionProgress::PRODUCTION_PARTIAL => GreigeProductionProgress::PRODUCTION_PARTIAL,
            GreigeProductionProgress::PRODUCTION_IN_PROGRESS => GreigeProductionProgress::PRODUCTION_IN_PROGRESS,
            GreigeProductionProgress::RECEIVING_NONE => GreigeProductionProgress::RECEIVING_NONE,
            GreigeProductionProgress::RECEIVING_PARTIAL => GreigeProductionProgress::RECEIVING_PARTIAL,
            GreigeProductionProgress::RECEIVING_DONE => GreigeProductionProgress::RECEIVING_DONE,
            PurchaseOrderStages::LABEL_RECEIVED => PurchaseOrderStages::LABEL_RECEIVED,
        ];

        foreach ([PurchaseOrderType::YARN, PurchaseOrderType::PRODUCT] as $type) {
            foreach (PurchaseOrderStages::labelsFor($type) as $label) {
                $options[$label] = $label;
                $partial = $label.PurchaseOrderStages::PARTIAL_SUFFIX;
                $options[$partial] = $partial;
            }
        }

        return $options;
    }

    /**
     * 編集画面で生産工程を手で選んでよいか。
     *
     * 生機は開始の前でも後でも false（工程は編集から出さない）。
     * 製品は入荷前なら true。糸は工程を手で置かないので false。
     *
     * @param  object  $po  発注の表示行。type と入荷数量の判定に使う
     * @return bool  工程セレクトを出してよいとき true
     */
    public static function manualStageEditable(object $po): bool
    {
        $type = (string) ($po->type ?? '');
        if ($type === PurchaseOrderType::GREIGE) {
            return false;
        }
        if ($type !== PurchaseOrderType::PRODUCT) {
            return false;
        }

        if (self::isPartial($po) || (string) ($po->status ?? '') === PurchaseOrderStatus::RECEIVED) {
            return PurchaseOrder::receivedQtyFor((int) $po->id, $po) <= 0;
        }

        return PurchaseOrder::receivedQtyFor((int) $po->id, $po) <= 0;
    }

    public static function effectiveManualStage(object $po): ?string
    {
        $poId = (int) ($po->id ?? 0);
        $overlay = Schema::hasTable('purchase_orders')
            ? (PurchaseOrder::query()->find($poId)?->manualStageValue() ?? '')
            : '';
        $type = (string) ($po->type ?? '');

        if ($type === PurchaseOrderType::PRODUCT) {
            $raw = $overlay !== '' ? $overlay : (string) ($po->manual_stage ?? $po->stage ?? '');

            return PurchaseOrderStages::normalizeProductManualStage($raw !== '' ? $raw : null);
        }

        if ($type === PurchaseOrderType::GREIGE) {
            $raw = $overlay !== '' ? $overlay : (string) ($po->manual_stage ?? '');

            return PurchaseOrderStages::normalizeGreigeManualStage($raw !== '' ? $raw : null);
        }

        return null;
    }

    private static function resolveBaseStage(object $po): string
    {
        return match ((string) ($po->type ?? PurchaseOrderType::PRODUCT)) {
            PurchaseOrderType::YARN => self::resolveYarnStage($po),
            PurchaseOrderType::GREIGE => self::resolveGreigeStage($po),
            PurchaseOrderType::PRODUCT => self::resolveProductStage($po),
            default => PurchaseOrderStages::LABEL_DRAFT,
        };
    }

    private static function resolveYarnStage(object $po): string
    {
        $poId = (int) ($po->id ?? 0);
        $received = PurchaseOrder::receivedQtyFor($poId, $po);

        if ($received > 0) {
            return PurchaseOrderStages::YARN_RECEIVED_AT_WEAVING;
        }

        if (! empty($po->shipped_at)) {
            return PurchaseOrderStages::YARN_SHIPPED;
        }

        return PurchaseOrderStages::YARN_ORDERED;
    }

    private static function resolveGreigeStage(object $po): string
    {
        $poId = (int) ($po->id ?? 0);
        $received = PurchaseOrder::receivedQtyFor($poId, $po);

        if ($received > 0) {
            return PurchaseOrderStages::GREIGE_SHIPPED;
        }

        $manual = self::effectiveManualStage($po);
        if ($manual === PurchaseOrderStages::GREIGE_WEAVING) {
            return PurchaseOrderStages::GREIGE_WEAVING;
        }

        if (\App\Support\Inventory\GreigeYarnReadiness::allRequiredYarnReceived($po)) {
            return PurchaseOrderStages::GREIGE_YARN_READY;
        }

        return PurchaseOrderStages::GREIGE_ORDERED;
    }

    private static function resolveProductStage(object $po): string
    {
        $poId = (int) ($po->id ?? 0);
        $received = PurchaseOrder::receivedQtyFor($poId, $po);

        if ($received > 0) {
            return PurchaseOrderStages::PRODUCT_IN_STOCK;
        }

        return self::effectiveManualStage($po) ?? PurchaseOrderStages::PRODUCT_DYEING;
    }
}
