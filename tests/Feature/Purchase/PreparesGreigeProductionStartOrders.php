<?php

namespace Tests\Feature\Purchase;

use App\Models\Master\Greige;
use App\Models\Master\Material;
use App\Models\Master\Product;
use App\Models\Master\ShipTo;
use App\Models\Master\Supplier;
use App\Models\Purchase\GreigeProductionStart;
use App\Models\Purchase\GreigeProductionStartLine;
use App\Models\Purchase\PurchaseOrder;
use App\Models\Purchase\PurchaseOrderLine;
use App\Models\Receiving\Receiving;
use App\Models\Receiving\ReceivingLine;
use App\Support\Master\ShipToType;
use App\Support\Purchase\PurchaseOrderStatus;
use App\Support\Purchase\PurchaseOrderType;

/**
 * スライス2の入口・開始画面・開始登録と、スライス4の決まり役テストで使う発注の準備。
 *
 * 発注詳細を開けるよう、生機・製品には品番マスタを付ける。
 * 生機の明細が複数あるときは、品番が重ならないよう生機マスタを明細ごとに作る。
 */
trait PreparesGreigeProductionStartOrders
{
    /** 開始登録の印（文書全体の印P） */
    private const REQUEST_ID_P = '11111111-1111-1111-1111-111111111111';

    /** 開始登録の印（文書全体の印Q）。同じ表で印Pと同時に使う */
    private const REQUEST_ID_Q = '22222222-2222-2222-2222-222222222222';

    /** 開始登録の印。同じ発注で印P・印Qと同時に使う */
    private const REQUEST_ID_R = '33333333-3333-3333-3333-333333333333';

    /**
     * 開始画面 GET の URL を返す。
     *
     * @param  PurchaseOrder  $order  対象発注
     * @return string  発注配下の開始画面 URL
     */
    private function startUrl(PurchaseOrder $order): string
    {
        return route('purchases.greige-production-start.create', $order->id);
    }

    /**
     * 開始登録 POST の URL を返す。GET と同じパスである。
     *
     * @param  PurchaseOrder  $order  対象発注
     * @return string  発注配下の開始登録 URL
     */
    private function startStoreUrl(PurchaseOrder $order): string
    {
        return route('purchases.greige-production-start.store', $order->id);
    }

    /**
     * 基準の生機発注を作る。
     *
     * @param  array{status?: string}  $overrides  上書きする発注の値
     * @return PurchaseOrder  明細を読み込んだ発注
     */
    private function makeGreigeOrder(array $overrides = []): PurchaseOrder
    {
        return $this->makeOrder(
            PurchaseOrderType::GREIGE,
            $overrides['status'] ?? PurchaseOrderStatus::ORDERED,
            [['qty_tan' => '10.00']],
        );
    }

    /**
     * 加工先・納品先付きの発注と明細を作る。
     *
     * @param  string  $type  PurchaseOrderType の値
     * @param  string  $status  PurchaseOrderStatus の値
     * @param  list<array{qty_tan: string, received_qty_tan?: string}>  $lines  明細の反数
     * @return PurchaseOrder  明細と生機マスタを読み込んだ発注。生機の複数明細は品番がそれぞれ別
     */
    private function makeOrder(string $type, string $status, array $lines): PurchaseOrder
    {
        $supplier = Supplier::query()->create([
            'name' => 'テスト加工場',
            'type' => 'weaving',
        ]);
        $shipTo = ShipTo::query()->create([
            'name' => 'テスト納品先',
            'type' => ShipToType::DYEING,
        ]);
        $order = PurchaseOrder::query()->create([
            'code' => 'PO-S2-'.bin2hex(random_bytes(4)),
            'type' => $type,
            'status' => $status,
            'supplier_id' => $supplier->id,
            'ship_to_id' => $shipTo->id,
            'order_date' => '2026-12-01',
            'due_date' => '2026-12-20',
        ]);

        $product = null;
        $sharedGreige = null;
        if ($type === PurchaseOrderType::PRODUCT) {
            $sharedGreige = $this->createTestGreige();
            $product = Product::query()->create([
                'greige_id' => $sharedGreige->id,
                'sku' => 'FAB-S2-'.bin2hex(random_bytes(3)),
                'name' => 'テスト製品',
                'color' => 'ホワイト',
                'price' => 1000,
                'category' => '生地',
                'unit' => '反',
                'meters_per_tan' => 50,
            ]);
        }

        foreach ($lines as $index => $line) {
            $greigeId = null;
            if ($type === PurchaseOrderType::GREIGE) {
                $greigeId = $this->createTestGreige($index + 1)->id;
            } elseif ($type === PurchaseOrderType::PRODUCT) {
                $greigeId = $sharedGreige->id;
            }

            PurchaseOrderLine::query()->create([
                'purchase_order_id' => $order->id,
                'line_no' => $index + 1,
                'qty_tan' => $line['qty_tan'],
                'received_qty_tan' => $line['received_qty_tan'] ?? '0.00',
                'greige_id' => $greigeId,
                'product_id' => $type === PurchaseOrderType::PRODUCT ? $product->id : null,
                'meters_per_tan' => $type === PurchaseOrderType::GREIGE ? 100 : ($type === PurchaseOrderType::PRODUCT ? 50 : null),
            ]);
        }

        return $order->fresh(['lines.greige']);
    }

    /**
     * 仕様の混在3明細（開始可能が正の行と0の行）を持つ生機発注を返す。
     *
     * 処理の流れ:
     * 1. 明細A・B・Cを、発注反数と入荷済控えつきで保存する。品番は3つとも別
     * 2. Aに開始実績 3.00（印P）、Cに開始実績 5.00（印Q）を足す。印は表の重複禁止のため別にする
     * 3. Bには開始実績を置かない
     * 4. Aに入荷実績 2.00、Cに入荷実績 3.00 を足す。控えと同じ値。Bには入荷実績を置かない
     *
     * @return PurchaseOrder  明細と生機マスタを読み込んだ発注。行順は line_no（A, B, C）
     */
    private function makeMixedThreeLines(): PurchaseOrder
    {
        $order = $this->makeOrder(PurchaseOrderType::GREIGE, PurchaseOrderStatus::ORDERED, [
            ['qty_tan' => '10.00', 'received_qty_tan' => '2.00'],
            ['qty_tan' => '8.00'],
            ['qty_tan' => '5.00', 'received_qty_tan' => '3.00'],
        ]);
        $this->addStartQty($order, $order->lines[0], '3.00', self::REQUEST_ID_P);
        $this->addStartQty($order, $order->lines[2], '5.00', self::REQUEST_ID_Q);
        $this->addReceivingQty($order->lines[0], '2.00');
        $this->addReceivingQty($order->lines[2], '3.00');

        return $order->fresh(['lines.greige']);
    }

    /**
     * 生機入荷の混在明細。AとCは入荷可能が正、Bは開始なし、Dは開始分がすべて入荷済み。
     *
     * @return PurchaseOrder  明細と生機マスタを読み込んだ発注。行順は line_no（A, B, C, D）
     */
    private function makeReceivingMixedLines(): PurchaseOrder
    {
        $order = $this->makeOrder(PurchaseOrderType::GREIGE, PurchaseOrderStatus::ORDERED, [
            ['qty_tan' => '10.00', 'received_qty_tan' => '2.00'],
            ['qty_tan' => '8.00'],
            ['qty_tan' => '5.00', 'received_qty_tan' => '3.00'],
            ['qty_tan' => '4.00', 'received_qty_tan' => '2.00'],
        ]);
        $this->addStartQty($order, $order->lines[0], '3.00', self::REQUEST_ID_P);
        $this->addStartQty($order, $order->lines[2], '5.00', self::REQUEST_ID_Q);
        $this->addStartQty($order, $order->lines[3], '2.00', self::REQUEST_ID_R);
        $this->addReceivingQty($order->lines[0], '2.00');
        $this->addReceivingQty($order->lines[2], '3.00');
        $this->addReceivingQty($order->lines[3], '2.00');

        return $order->fresh(['lines.greige']);
    }

    /**
     * 仕様の「糸残100kg」。開始実績は置かない。既存シーダーの発注は使わない。
     *
     * @return PurchaseOrder  明細と糸マスタを読み込んだ糸発注
     */
    private function makeYarnRemaining100Kg(): PurchaseOrder
    {
        $material = Material::query()->create([
            'sku' => 'Y-R08-01',
            'type' => Material::TYPE_YARN,
            'name' => 'テスト糸',
            'unit' => 'kg',
        ]);
        $order = $this->makeOrder(PurchaseOrderType::YARN, PurchaseOrderStatus::ORDERED, [
            ['qty_tan' => '0.00'],
        ]);
        $order->lines[0]->update([
            'material_id' => $material->id,
            'qty_kg' => 100,
            'received_qty_kg' => 0,
            'qty_tan' => 0,
            'meters_per_tan' => null,
            'greige_id' => null,
        ]);

        return $order->fresh(['lines.material']);
    }

    /**
     * テスト用の生機マスタを1件作る。
     *
     * SKU は呼び出しごとに別の値にする。混在明細で品番を区別するためである。
     *
     * @param  int|null  $lineNo  明細番号。SKU の一部にする。無ければ付けない
     * @return Greige  保存した生機
     */
    private function createTestGreige(?int $lineNo = null): Greige
    {
        $suffix = $lineNo !== null ? $lineNo.'-' : '';

        return Greige::query()->create([
            'sku' => 'KB-S2-'.$suffix.bin2hex(random_bytes(3)),
            'name' => 'テスト生機',
            'category' => '生地',
            'unit' => '反',
            'meters_per_tan' => 100,
        ]);
    }

    /**
     * 指定明細に開始実績を1件足す。
     *
     * @param  PurchaseOrder  $order  開始登録が指す発注
     * @param  PurchaseOrderLine  $line  実績を付ける明細
     * @param  string  $qtyTan  今回開始反数
     * @param  string  $requestId  開始登録の印
     * @return void 行の追加だけ行う
     */
    private function addStartQty(
        PurchaseOrder $order,
        PurchaseOrderLine $line,
        string $qtyTan,
        string $requestId = self::REQUEST_ID_P,
    ): void {
        $start = GreigeProductionStart::query()->create([
            'request_id' => $requestId,
            'purchase_order_id' => $order->id,
        ]);
        GreigeProductionStartLine::query()->create([
            'greige_production_start_id' => $start->id,
            'purchase_order_line_id' => $line->id,
            'qty_tan' => $qtyTan,
        ]);
    }

    /**
     * 指定明細に入荷実績を1件足す。
     *
     * 入荷1回のヘッダを作り、その明細の qty_tan だけを入れる。
     * 決まり役の入荷済みは、この入荷明細の合計を見る。
     *
     * @param  PurchaseOrderLine  $line  実績を付ける明細
     * @param  string  $qtyTan  今回入荷反数
     * @return void 行の追加だけ行う
     */
    private function addReceivingQty(PurchaseOrderLine $line, string $qtyTan): void
    {
        $receiving = Receiving::query()->create([
            'code' => 'RCV-S2-'.bin2hex(random_bytes(3)),
            'received_date' => '2026-12-01',
        ]);
        ReceivingLine::query()->create([
            'receiving_id' => $receiving->id,
            'purchase_order_line_id' => $line->id,
            'line_no' => 1,
            'qty_tan' => $qtyTan,
            'qty_m' => 0,
            'qty_kg' => 0,
        ]);
    }
}
