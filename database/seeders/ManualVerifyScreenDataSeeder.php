<?php

namespace Database\Seeders;

use App\Models\Master\Greige;
use App\Models\Master\Material;
use App\Models\Master\ShipTo;
use App\Models\Master\Supplier;
use App\Models\Purchase\GreigeProductionStart;
use App\Models\Purchase\GreigeProductionStartLine;
use App\Models\Purchase\PurchaseOrder;
use App\Models\Purchase\PurchaseOrderLine;
use App\Models\Receiving\Receiving;
use App\Models\Receiving\ReceivingLine;
use App\Models\Recipe\GreigeRecipe;
use App\Models\Recipe\GreigeRecipeLine;
use App\Models\Yarn\YarnAllocation;
use App\Services\Yarn\YarnStockMovementRecorder;
use App\Support\Master\ShipToType;
use App\Support\Purchase\PurchaseOrderStatus;
use App\Support\Purchase\PurchaseOrderType;
use Database\Seeders\Concerns\EnablesGreigeStartReadiness;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * 検証用 MySQL（portfolio_verify）へ、未実施のブラウザ手動確認用の発注を入れる。
 *
 * 開発用 portfolio では実行しない。性能の約1万件は PerformanceVerifySeeder が入れる。
 */
class ManualVerifyScreenDataSeeder extends Seeder
{
    use EnablesGreigeStartReadiness;

    /** このシーダーだけが書いてよい接続先 */
    private const VERIFY_DATABASE = 'portfolio_verify';

    /**
     * 検証用DBだけに、手動確認用の発注を保存する。
     *
     * @return void 保存だけ行う
     */
    public function run(): void
    {
        $this->assertVerifyDatabase();

        $supplier = Supplier::query()->create([
            'name' => 'テスト加工場',
            'type' => 'weaving',
        ]);
        $shipTo = ShipTo::query()->create([
            'name' => 'テスト納品先',
            'type' => ShipToType::DYEING,
        ]);

        $this->makeBase($supplier, $shipTo);
        $this->makeMixedStartLines($supplier, $shipTo);
        $this->makeShortage($supplier, $shipTo);
        $this->makeResubmit($supplier, $shipTo);
        $this->makeSuccess5Kg($supplier, $shipTo);
        $this->makeFailureD($supplier, $shipTo);
        $this->makeReceivingScreen($supplier, $shipTo);
        $this->makeReceivingErrors($supplier, $shipTo);
        $this->makePerformanceFiveLines($supplier, $shipTo);

        $this->printGuide();
    }

    /**
     * 接続先が検証用であることを確認する。開発用では止める。
     *
     * @return void 合わなければ例外
     */
    private function assertVerifyDatabase(): void
    {
        $name = (string) config('database.connections.mysql.database');
        if ($name !== self::VERIFY_DATABASE) {
            throw new RuntimeException(
                'このシーダーは '.$name.' では実行できない。DB_DATABASE を portfolio_verify にしてから再実行する。'
            );
        }
    }

    /**
     * 基準の生機（開始できる1明細）。リンク位置・キャンセル・やり直し・使用性。
     *
     * @param  Supplier  $supplier  加工先
     * @param  ShipTo  $shipTo  納品先
     * @return void 1件保存する
     */
    private function makeBase(Supplier $supplier, ShipTo $shipTo): void
    {
        $order = $this->createGreigeOrder($supplier, $shipTo, 'PO-MAN-BASE', [
            ['sku' => 'KB-MAN-BASE', 'qty_tan' => '10.00', 'meters' => 40],
        ], '手動1・3・5・使用性。明細を選び 0.50 で登録できる');
        $yarn = $this->createYarn('Y-MAN-BASE', '基準用糸');
        $this->attachRecipe($order->lines[0]->greige, $yarn, 0.2000, 0.2500);
        $this->addStock($yarn, 100.000);
        $this->addAllocation($order, $yarn, 100.000);
    }

    /**
     * 混在3明細（A・Bは選べ、Cは開始可能0で「—」）。
     *
     * @param  Supplier  $supplier  加工先
     * @param  ShipTo  $shipTo  納品先
     * @return void 1件保存する
     */
    private function makeMixedStartLines(Supplier $supplier, ShipTo $shipTo): void
    {
        $order = $this->createGreigeOrder($supplier, $shipTo, 'PO-MAN-MIX', [
            ['sku' => 'KB-MAN-MIX-A', 'qty_tan' => '10.00', 'meters' => 40, 'received_qty_tan' => '2.00'],
            ['sku' => 'KB-MAN-MIX-B', 'qty_tan' => '8.00', 'meters' => 40],
            ['sku' => 'KB-MAN-MIX-C', 'qty_tan' => '5.00', 'meters' => 40, 'received_qty_tan' => '3.00'],
        ], '手動2・4。A開始可能7.00／B 8.00／Cは—。Cは操作できない');
        $this->addStart($order, $order->lines[0], '3.00');
        $this->addStart($order, $order->lines[2], '5.00');
        $this->addReceiving($order->lines[0], '2.00');
        $this->addReceiving($order->lines[2], '3.00');
        $yarn = $this->createYarn('Y-MAN-MIX', '混在用糸');
        $this->attachRecipe($order->lines[0]->greige, $yarn, 0.2000, 0.2500);
        $this->attachRecipe($order->lines[1]->greige, $yarn, 0.2000, 0.2500);
        $this->attachRecipe($order->lines[2]->greige, $yarn, 0.2000, 0.2500);
        $this->addStock($yarn, 10000.000);
        $this->addAllocation($order, $yarn, 10000.000);
    }

    /**
     * 糸不足の内訳（S2-04-07）。A 1.00・B 0.75 で登録すると B 案内になる。
     *
     * @param  Supplier  $supplier  加工先
     * @param  ShipTo  $shipTo  納品先
     * @return void 1件保存する
     */
    private function makeShortage(Supplier $supplier, ShipTo $shipTo): void
    {
        $order = $this->createGreigeOrder($supplier, $shipTo, 'PO-MAN-SHORT', [
            ['sku' => 'KB-MAN-SH-A', 'qty_tan' => '10.00', 'meters' => 100],
            ['sku' => 'KB-MAN-SH-B', 'qty_tan' => '10.00', 'meters' => 80],
        ], '手動6。Aを1.00・Bを0.75で登録。糸X不足7kg・糸Y不足2kg。Zは出ない');
        $yarnX = $this->createYarn('Y-001', 'テスト糸X');
        $yarnY = $this->createYarn('Y-002', 'テスト糸Y');
        $yarnZ = $this->createYarn('Y-003', 'テスト糸Z');
        $this->attachRecipe($order->lines[0]->greige, $yarnX, 0.1600, 0.2500, [
            ['material' => $yarnY, 'qty_per_m' => 0.0640],
            ['material' => $yarnZ, 'qty_per_m' => 0.0100],
        ]);
        $this->attachRecipe($order->lines[1]->greige, $yarnX, 0.1600, 0.2500, [
            ['material' => $yarnY, 'qty_per_m' => 0.1200],
            ['material' => $yarnZ, 'qty_per_m' => 0.0100],
        ]);
        $this->addStock($yarnX, 25.000);
        $this->addStock($yarnY, 15.000);
        $this->addStock($yarnZ, 100.000);

        $yarnPo = PurchaseOrder::query()->create([
            'code' => 'PO-MAN-YARN-X',
            'type' => PurchaseOrderType::YARN,
            'status' => PurchaseOrderStatus::ORDERED,
            'supplier_id' => $supplier->id,
            'ship_to_id' => $shipTo->id,
            'order_date' => '2026-12-01',
            'due_date' => '2026-12-20',
            'arrival_memo' => '手動6の未入荷残。実在庫には含めない',
        ]);
        PurchaseOrderLine::query()->create([
            'purchase_order_id' => $yarnPo->id,
            'line_no' => 1,
            'material_id' => $yarnX->id,
            'qty_kg' => 100.000,
            'received_qty_kg' => 0,
            'qty_tan' => 0,
        ]);
    }

    /**
     * 長さ40の一部開始。0.50 は不足、0.25 は足りる。
     *
     * @param  Supplier  $supplier  加工先
     * @param  ShipTo  $shipTo  納品先
     * @return void 1件保存する
     */
    private function makeResubmit(Supplier $supplier, ShipTo $shipTo): void
    {
        $order = $this->createGreigeOrder($supplier, $shipTo, 'PO-MAN-RESUB', [
            ['sku' => 'KB-MAN-RESUB', 'qty_tan' => '10.00', 'meters' => 40],
        ], '手動7。0.50で不足→0.25に直して同じ印で再送。在庫2.500kg');
        $order->lines[0]->greige->update(['meters_per_tan' => 100]);
        $this->addStart($order, $order->lines[0], '3.00');
        $yarn = $this->createYarn('Y-MAN-RESUB', '再送用糸');
        $this->attachRecipe($order->lines[0]->greige, $yarn, 0.2000, 0.2500);
        $this->addStock($yarn, 2.500);
        $this->addAllocation($order, $yarn, 10.000);
    }

    /**
     * 1明細・必要5kg。0.50 で成功し、発注詳細の案内を見る。
     *
     * @param  Supplier  $supplier  加工先
     * @param  ShipTo  $shipTo  納品先
     * @return void 1件保存する
     */
    private function makeSuccess5Kg(Supplier $supplier, ShipTo $shipTo): void
    {
        $order = $this->createGreigeOrder($supplier, $shipTo, 'PO-MAN-OK5', [
            ['sku' => 'KB-MAN-OK5', 'qty_tan' => '10.00', 'meters' => 40],
        ], '手動8。0.50で登録成功。案内「生産開始を登録しました。」');
        $order->lines[0]->greige->update(['meters_per_tan' => 100]);
        $yarn = $this->createYarn('Y-MAN-OK5', '成功用糸');
        $this->attachRecipe($order->lines[0]->greige, $yarn, 0.2000, 0.2500);
        $this->addStock($yarn, 10.000);
        $this->addAllocation($order, $yarn, 10.000);
    }

    /**
     * 引当なし／不足の D。実在庫は足りる。
     *
     * @param  Supplier  $supplier  加工先
     * @param  ShipTo  $shipTo  納品先
     * @return void 2件保存する
     */
    private function makeFailureD(Supplier $supplier, ShipTo $shipTo): void
    {
        $none = $this->createGreigeOrder($supplier, $shipTo, 'PO-MAN-D-NONE', [
            ['sku' => 'KB-MAN-D-NONE', 'qty_tan' => '10.00', 'meters' => 40],
        ], '手動9。引当なし。0.50でD。赤枠と糸内訳は出ない');
        $none->lines[0]->greige->update(['meters_per_tan' => 100]);
        $yarnNone = $this->createYarn('Y-MAN-D-NONE', 'D用糸（引当なし）');
        $this->attachRecipe($none->lines[0]->greige, $yarnNone, 0.2000, 0.2500);
        $this->addStock($yarnNone, 5.000);

        $short = $this->createGreigeOrder($supplier, $shipTo, 'PO-MAN-D-SHORT', [
            ['sku' => 'KB-MAN-D-SHORT', 'qty_tan' => '10.00', 'meters' => 40],
        ], '手動9。引当1.000kg（必要5kgより少ない）。0.50でD');
        $short->lines[0]->greige->update(['meters_per_tan' => 100]);
        $this->addStart($short, $short->lines[0], '3.00');
        $yarnShort = $this->createYarn('Y-MAN-D-SHORT', 'D用糸（引当不足）');
        $this->attachRecipe($short->lines[0]->greige, $yarnShort, 0.2000, 0.2500);
        $this->addStock($yarnShort, 5.000);
        $this->addAllocation($short, $yarnShort, 1.000);
    }

    /**
     * 入荷待ち一覧と「—」。出る発注と出ない発注を並べる。
     *
     * @param  Supplier  $supplier  加工先
     * @param  ShipTo  $shipTo  納品先
     * @return void 3件保存する
     */
    private function makeReceivingScreen(Supplier $supplier, ShipTo $shipTo): void
    {
        $mix = $this->createGreigeOrder($supplier, $shipTo, 'PO-MAN-RCV-MIX', [
            ['sku' => 'KB-MAN-RCV-A', 'qty_tan' => '10.00', 'meters' => 100, 'received_qty_tan' => '2.00'],
            ['sku' => 'KB-MAN-RCV-B', 'qty_tan' => '8.00', 'meters' => 100],
            ['sku' => 'KB-MAN-RCV-C', 'qty_tan' => '5.00', 'meters' => 100, 'received_qty_tan' => '3.00'],
            ['sku' => 'KB-MAN-RCV-D', 'qty_tan' => '4.00', 'meters' => 100, 'received_qty_tan' => '2.00'],
        ], '手動10。待ちに出る。A入荷可能1.00／C 2.00。BとDは—');
        $this->addStart($mix, $mix->lines[0], '3.00');
        $this->addStart($mix, $mix->lines[2], '5.00');
        $this->addStart($mix, $mix->lines[3], '2.00');
        $this->addReceiving($mix->lines[0], '2.00');
        $this->addReceiving($mix->lines[2], '3.00');
        $this->addReceiving($mix->lines[3], '2.00');
        $this->enableRemainingProductionStart($mix, 'Y-MAN-RCV-MIX', '入荷混在用糸');

        $none = $this->createGreigeOrder($supplier, $shipTo, 'PO-MAN-WAIT-NONE', [
            ['sku' => 'KB-MAN-WAIT-NONE', 'qty_tan' => '10.00', 'meters' => 100],
        ], '手動10。開始なし。待ち一覧に出ない');
        $this->enableRemainingProductionStart($none, 'Y-MAN-WAIT-NONE', '開始なし確認用糸');

        $full = $this->createGreigeOrder($supplier, $shipTo, 'PO-MAN-WAIT-FULL', [
            ['sku' => 'KB-MAN-WAIT-FULL', 'qty_tan' => '10.00', 'meters' => 100, 'received_qty_tan' => '4.00'],
        ], '手動10。開始4.00・入荷4.00。待ち一覧に出ない');
        $this->addStart($full, $full->lines[0], '4.00');
        $this->addReceiving($full->lines[0], '4.00');
        $this->enableRemainingProductionStart($full, 'Y-MAN-WAIT-FULL', '入荷済確認用糸');
    }

    /**
     * 開始なしと上限超過、画面表示後の上限、入荷番号つき案内。
     *
     * @param  Supplier  $supplier  加工先
     * @param  ShipTo  $shipTo  納品先
     * @return void 4件保存する
     */
    private function makeReceivingErrors(Supplier $supplier, ShipTo $shipTo): void
    {
        $noStart = $this->createGreigeOrder($supplier, $shipTo, 'PO-MAN-RCV-NOSTART', [
            ['sku' => 'KB-MAN-NS-A', 'qty_tan' => '10.00', 'meters' => 100],
            ['sku' => 'KB-MAN-NS-B', 'qty_tan' => '8.00', 'meters' => 100],
        ], '手動11。Aは開始4.00で入荷可。Bは開始なしで—');
        $this->addStart($noStart, $noStart->lines[0], '4.00');
        $this->enableRemainingProductionStart($noStart, 'Y-MAN-NS', '開始なし明細用糸');

        $this->createStartedReceivable($supplier, $shipTo, 'PO-MAN-RCV-LIM2', 'KB-MAN-LIM2', '手動12。開始4.00。先に2.00入荷してから4.00を送り「2反以下」');
        $this->createStartedReceivable($supplier, $shipTo, 'PO-MAN-RCV-LIM0', 'KB-MAN-LIM0', '手動12。開始4.00。先に4.00入荷してから4.00を送り「0反以下」');
        $this->createStartedReceivable($supplier, $shipTo, 'PO-MAN-RCV-OK', 'KB-MAN-RCV-OK', '手動13。1.00反で入荷。成功案内に入荷番号が出る');
    }

    /**
     * 性能測定用の5明細（約1万件の関連データは入れない）。
     *
     * @param  Supplier  $supplier  加工先
     * @param  ShipTo  $shipTo  納品先
     * @return void 2件保存する
     */
    private function makePerformanceFiveLines(Supplier $supplier, ShipTo $shipTo): void
    {
        $startLines = [];
        for ($i = 1; $i <= 5; $i++) {
            $startLines[] = [
                'sku' => 'KB-MAN-NF03-S'.$i,
                'qty_tan' => '10.00',
                'meters' => 40,
            ];
        }
        $start = $this->createGreigeOrder(
            $supplier,
            $shipTo,
            'PO-MAN-NF03-S',
            $startLines,
            'NF-03-01。5明細を各1.00で開始。約1万件はまだ入れていない'
        );
        $yarnStart = $this->createYarn('Y-MAN-NF03-S', '性能・開始用糸');
        foreach ($start->lines as $line) {
            $this->attachRecipe($line->greige, $yarnStart, 0.2000, 0.2500);
        }
        $this->addStock($yarnStart, 100.000);
        $this->addAllocation($start, $yarnStart, 100.000);

        // 反コードは「品番-発注番号-連番」で30文字まで。長い番号だと入荷保存が失敗する。
        $recvLines = [];
        for ($i = 1; $i <= 5; $i++) {
            $recvLines[] = [
                'sku' => 'KB-N3R'.$i,
                'qty_tan' => '10.00',
                'meters' => 100,
            ];
        }
        $recv = $this->createGreigeOrder(
            $supplier,
            $shipTo,
            'PO-N3R',
            $recvLines,
            'NF-03-02。各開始4.00済み。各1.00で入荷。約1万件はまだ入れていない'
        );
        foreach ($recv->lines as $line) {
            $this->addStart($recv, $line, '4.00');
        }
        $this->enableRemainingProductionStart($recv, 'Y-MAN-N3R', '性能入荷用糸');
    }

    /**
     * 開始4.00・入荷なしの生機1明細を作る。
     *
     * @param  Supplier  $supplier  加工先
     * @param  ShipTo  $shipTo  納品先
     * @param  string  $code  発注番号
     * @param  string  $sku  生機品番
     * @param  string  $memo  一覧メモ
     * @return PurchaseOrder 保存した発注
     */
    private function createStartedReceivable(
        Supplier $supplier,
        ShipTo $shipTo,
        string $code,
        string $sku,
        string $memo,
    ): PurchaseOrder {
        $order = $this->createGreigeOrder($supplier, $shipTo, $code, [
            ['sku' => $sku, 'qty_tan' => '10.00', 'meters' => 100],
        ], $memo);
        $this->addStart($order, $order->lines[0], '4.00');
        $this->enableRemainingProductionStart($order, 'Y-'.$sku, '入荷確認用糸 '.$sku);

        return $order;
    }

    /**
     * 生機発注と明細を保存する。
     *
     * @param  Supplier  $supplier  加工先
     * @param  ShipTo  $shipTo  納品先
     * @param  string  $code  発注番号（30文字以内）
     * @param  list<array{sku: string, qty_tan: string, meters: int, received_qty_tan?: string}>  $lines  明細
     * @param  string  $memo  入荷予定メモ（一覧で見分け用）
     * @return PurchaseOrder 明細と生機を読み込んだ発注
     */
    private function createGreigeOrder(
        Supplier $supplier,
        ShipTo $shipTo,
        string $code,
        array $lines,
        string $memo,
    ): PurchaseOrder {
        $order = PurchaseOrder::query()->create([
            'code' => $code,
            'type' => PurchaseOrderType::GREIGE,
            'status' => PurchaseOrderStatus::ORDERED,
            'supplier_id' => $supplier->id,
            'ship_to_id' => $shipTo->id,
            'order_date' => '2026-12-01',
            'due_date' => '2026-12-20',
            'arrival_memo' => $memo,
        ]);

        foreach ($lines as $index => $line) {
            $greige = Greige::query()->create([
                'sku' => $line['sku'],
                'name' => '手動確認用生機',
                'category' => '生地',
                'unit' => '反',
                'meters_per_tan' => $line['meters'],
            ]);
            PurchaseOrderLine::query()->create([
                'purchase_order_id' => $order->id,
                'line_no' => $index + 1,
                'greige_id' => $greige->id,
                'qty_tan' => $line['qty_tan'],
                'meters_per_tan' => $line['meters'],
                'received_qty_tan' => $line['received_qty_tan'] ?? '0.00',
            ]);
        }

        return $order->fresh(['lines.greige']);
    }

    /**
     * 糸マスタを1件作る。
     *
     * @param  string  $sku  糸品番
     * @param  string  $name  表示名
     * @return Material 保存した糸
     */
    private function createYarn(string $sku, string $name): Material
    {
        return Material::query()->create([
            'sku' => $sku,
            'type' => Material::TYPE_YARN,
            'name' => $name,
            'unit' => 'kg',
        ]);
    }

    /**
     * 生機へレシピを付ける。追加の糸行があれば同じレシピに足す。
     *
     * @param  Greige|null  $greige  明細の生機
     * @param  Material  $yarn  1本目の糸
     * @param  float  $qtyPerM  1mあたりkg
     * @param  float  $lossRate  ロス率
     * @param  list<array{material: Material, qty_per_m: float}>  $extraLines  2本目以降
     * @return void 行の追加だけ行う
     */
    private function attachRecipe(
        ?Greige $greige,
        Material $yarn,
        float $qtyPerM,
        float $lossRate,
        array $extraLines = [],
    ): void {
        if ($greige === null) {
            return;
        }

        $recipe = GreigeRecipe::query()->create([
            'greige_id' => $greige->id,
            'loss_rate' => $lossRate,
            'weaving_cost' => 100,
        ]);
        GreigeRecipeLine::query()->create([
            'greige_recipe_id' => $recipe->id,
            'material_id' => $yarn->id,
            'qty_per_m' => $qtyPerM,
        ]);
        foreach ($extraLines as $extra) {
            GreigeRecipeLine::query()->create([
                'greige_recipe_id' => $recipe->id,
                'material_id' => $extra['material']->id,
                'qty_per_m' => $extra['qty_per_m'],
            ]);
        }
    }

    /**
     * 糸の実在庫を増減記録の合計として置く。
     *
     * @param  Material  $yarn  対象の糸
     * @param  float  $qtyKg  正のkg
     * @return void 行の追加だけ行う
     */
    private function addStock(Material $yarn, float $qtyKg): void
    {
        YarnStockMovementRecorder::recordAdjustment(
            (int) $yarn->id,
            $qtyKg,
            '2026-12-01',
            '手動確認の初期在庫 '.$yarn->sku,
        );
    }

    /**
     * 対象発注の糸引当を置く。
     *
     * @param  PurchaseOrder  $order  生機発注
     * @param  Material  $yarn  糸
     * @param  float  $qtyKg  引当kg
     * @return void 行の追加だけ行う
     */
    private function addAllocation(PurchaseOrder $order, Material $yarn, float $qtyKg): void
    {
        YarnAllocation::query()->create([
            'purchase_order_id' => $order->id,
            'material_id' => $yarn->id,
            'qty_kg' => $qtyKg,
        ]);
    }

    /**
     * 開始実績を1件足す。印は画面の印Pとぶつからないよう毎回新しくする。
     *
     * @param  PurchaseOrder  $order  対象発注
     * @param  PurchaseOrderLine  $line  明細
     * @param  string  $qtyTan  今回開始
     * @return void 行の追加だけ行う
     */
    private function addStart(PurchaseOrder $order, PurchaseOrderLine $line, string $qtyTan): void
    {
        $start = GreigeProductionStart::query()->create([
            'request_id' => (string) Str::uuid(),
            'purchase_order_id' => $order->id,
        ]);
        GreigeProductionStartLine::query()->create([
            'greige_production_start_id' => $start->id,
            'purchase_order_line_id' => $line->id,
            'qty_tan' => $qtyTan,
        ]);
    }

    /**
     * 入荷実績を1件足す。
     *
     * @param  PurchaseOrderLine  $line  明細
     * @param  string  $qtyTan  今回入荷
     * @return void 行の追加だけ行う
     */
    private function addReceiving(PurchaseOrderLine $line, string $qtyTan): void
    {
        $meters = (int) $line->meters_per_tan * (float) $qtyTan;
        $receiving = Receiving::query()->create([
            'code' => 'RCV-MAN-'.substr((string) Str::uuid(), 0, 8),
            'received_date' => '2026-12-01',
        ]);
        ReceivingLine::query()->create([
            'receiving_id' => $receiving->id,
            'purchase_order_line_id' => $line->id,
            'line_no' => 1,
            'qty_tan' => $qtyTan,
            'qty_m' => $meters,
            'qty_kg' => 0,
        ]);
    }

    /**
     * 発注番号と使い方をコンソールに出す。
     *
     * @return void 表示だけ
     */
    private function printGuide(): void
    {
        $rows = [
            ['PO-MAN-BASE', '手動1・3・5、NF-06', '発注詳細→生産開始。0.50で登録可'],
            ['PO-MAN-MIX', '手動2・4', '開始画面。Cは—。Bのチェックを外して登録'],
            ['PO-MAN-SHORT', '手動6', 'A 1.00・B 0.75で糸不足の内訳'],
            ['PO-MAN-RESUB', '手動7', '0.50不足→0.25に直して再送'],
            ['PO-MAN-OK5', '手動8', '0.50で成功案内'],
            ['PO-MAN-D-NONE', '手動9', '引当なしでD'],
            ['PO-MAN-D-SHORT', '手動9', '引当不足でD'],
            ['PO-MAN-RCV-MIX', '手動10', '入荷待ちに出る。B・Dは—'],
            ['PO-MAN-WAIT-NONE', '手動10', '待ちに出ない（開始なし）'],
            ['PO-MAN-WAIT-FULL', '手動10', '待ちに出ない（開始分は入荷済み）'],
            ['PO-MAN-RCV-NOSTART', '手動11', 'Bは開始なし'],
            ['PO-MAN-RCV-LIM2', '手動12', '先に2.00入荷してから4.00'],
            ['PO-MAN-RCV-LIM0', '手動12', '先に4.00入荷してから4.00'],
            ['PO-MAN-RCV-OK', '手動13', '1.00入荷で番号つき案内'],
            ['PO-MAN-NF03-S', 'NF-03-01', '5明細各1.00開始（1万件は未投入）'],
            ['PO-N3R', 'NF-03-02', '5明細各1.00入荷（1万件は未投入）'],
        ];

        $this->command?->info('手動確認用の発注（検証用 portfolio_verify）');
        foreach ($rows as $row) {
            $this->command?->info($row[0].' | '.$row[1].' | '.$row[2]);
        }
    }
}
