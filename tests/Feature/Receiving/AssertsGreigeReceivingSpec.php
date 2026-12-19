<?php

namespace Tests\Feature\Receiving;

use App\Models\Inventory\GreigeRoll;
use App\Models\Purchase\GreigeProductionStart;
use App\Models\Purchase\GreigeProductionStartLine;
use App\Models\Purchase\PurchaseOrder;
use App\Models\Purchase\PurchaseOrderLine;
use App\Models\Receiving\Receiving;
use App\Models\Receiving\ReceivingLine;
use App\Models\Yarn\YarnAllocation;
use App\Models\Yarn\YarnStockMovement;
use App\Support\Purchase\PurchaseOrderType;
use Illuminate\Testing\TestResponse;

/**
 * スライス3の生機入荷テストで、送信配列・データ比較・開始の A／B／D を共用する。
 */
trait AssertsGreigeReceivingSpec
{
    /** 開始 A の上部一文。入荷では出さない */
    private const A_HEADER = '入力内容に不備があります。今回の登録は全件中止されました。';

    /** 開始の数量欄の文言。入荷では出さない */
    private const START_QTY_FORMAT = '数量を、0.25反以上・0.25反刻みの数値で入力してください';

    /** 開始 B の案内。入荷では出さない */
    private const B_MESSAGE = '糸在庫が不足しています';

    /** 開始 D の案内。入荷では出さない */
    private const D_MESSAGE = '登録できませんでした。内容は変わっていません。';

    /** 開始 D の上部一文。入荷では出さない */
    private const D_HEADER = '登録できませんでした。内容は変わっていません。もう一度「生産開始登録」を押してください。';

    /**
     * 生機入荷画面と同じ複数明細の送信配列を返す。
     *
     * @param  PurchaseOrder  $order  対象発注
     * @param  PurchaseOrderLine  $line  選ぶ明細
     * @param  float  $qtyTan  今回入荷（反）
     * @param  list<array{tan_qty: float, actual_qty_m: float}>|null  $rolls  反の行。省略時は1行
     * @param  float|null  $qtyMeters  明細の実測m。省略時は 今回反 × 長さ
     * @param  bool  $selected  この明細を選ぶか
     * @return array<string, mixed>  receivings.store へ送る本体
     */
    private function greigeStoreBody(
        PurchaseOrder $order,
        PurchaseOrderLine $line,
        float $qtyTan,
        ?array $rolls = null,
        ?float $qtyMeters = null,
        bool $selected = true,
    ): array {
        $meters = $qtyMeters ?? ($qtyTan * (float) $line->meters_per_tan);
        $rollLines = $rolls ?? [
            ['tan_qty' => $qtyTan, 'actual_qty_m' => $meters],
        ];

        $entry = [
            'po_line_id' => $line->id,
            'qty_tan' => $qtyTan,
            'qty_meters' => $meters,
            'rolls' => $rollLines,
        ];
        if ($selected) {
            $entry['selected'] = '1';
        }

        return [
            'type' => PurchaseOrderType::GREIGE,
            'po_id' => $order->id,
            'date' => '2026-12-18',
            'entries' => [$entry],
        ];
    }

    /**
     * 操作前後で、入荷・開始・糸が変わっていないことを見る値。
     *
     * @return array<string, mixed>  件数と、対象行の ID・数量
     */
    private function receivingDataSnapshot(): array
    {
        return [
            'receivings' => Receiving::query()->orderBy('id')->get(['id', 'code', 'received_date'])->toArray(),
            'receiving_lines' => ReceivingLine::query()
                ->orderBy('id')
                ->get(['id', 'receiving_id', 'purchase_order_line_id', 'qty_tan', 'qty_m', 'qty_kg'])
                ->toArray(),
            'rolls' => GreigeRoll::query()
                ->orderBy('id')
                ->get(['id', 'receiving_line_id', 'tan_qty', 'actual_qty_m'])
                ->toArray(),
            'po_lines' => PurchaseOrderLine::query()
                ->orderBy('id')
                ->get(['id', 'qty_tan', 'received_qty_tan', 'received_qty_m', 'received_qty_kg'])
                ->toArray(),
            'po_status' => PurchaseOrder::query()->orderBy('id')->pluck('status', 'id')->all(),
            'starts' => GreigeProductionStart::query()
                ->orderBy('id')
                ->get(['id', 'request_id', 'purchase_order_id'])
                ->toArray(),
            'start_lines' => GreigeProductionStartLine::query()
                ->orderBy('id')
                ->get(['id', 'greige_production_start_id', 'purchase_order_line_id', 'qty_tan'])
                ->toArray(),
            'yarn_movements' => YarnStockMovement::query()
                ->orderBy('id')
                ->get(['id', 'material_id', 'qty_kg', 'reference_type', 'reference_id'])
                ->toArray(),
            'yarn_allocations' => YarnAllocation::query()
                ->orderBy('id')
                ->get(['id', 'purchase_order_id', 'material_id', 'qty_kg'])
                ->toArray(),
        ];
    }

    /**
     * 開始の A／B／D の一文が出ていないことを確認する。
     *
     * @param  string  $html  応答の本文
     * @return void 合否は PHPUnit のアサーションで判定する
     */
    private function assertNotAbd(string $html): void
    {
        $this->assertStringNotContainsString(self::A_HEADER, $html);
        $this->assertStringNotContainsString(self::B_MESSAGE, $html);
        $this->assertStringNotContainsString(self::D_HEADER, $html);
        $this->assertStringNotContainsString(self::START_QTY_FORMAT, $html);
    }

    /**
     * 受付拒否（403）であり、A／B／D にも保存にもしないことを確認する。
     *
     * @param  TestResponse  $response  POST の応答
     * @param  array<string, mixed>  $before  操作前のスナップショット
     * @return void 合否は PHPUnit のアサーションで判定する
     */
    private function assertRejectedWithoutAbd(TestResponse $response, array $before): void
    {
        $response->assertForbidden();
        $this->assertNotAbd((string) $response->getContent());
        $this->assertSame($before, $this->receivingDataSnapshot());
    }

    /**
     * GET の窓口 create と、待ち一覧を絞る処理に lockForUpdate が無いことを読む。
     *
     * @return void 合否は PHPUnit のアサーションで判定する
     */
    private function assertCreateDoesNotLock(): void
    {
        $source = file_get_contents(app_path('Http/Controllers/ReceivingController.php'));
        $this->assertIsString($source);

        $createStart = strpos($source, 'public function create(');
        $storeStart = strpos($source, 'public function store(');
        $this->assertNotFalse($createStart);
        $this->assertNotFalse($storeStart);
        $createMethod = substr($source, $createStart, $storeStart - $createStart);
        $this->assertStringNotContainsString('lockForUpdate', $createMethod);

        $pendingStart = strpos($source, 'private function greigePendingWithReceivable(');
        $this->assertNotFalse($pendingStart);
        $pendingMethod = substr($source, $pendingStart);
        $this->assertStringNotContainsString('lockForUpdate', $pendingMethod);
    }
}
