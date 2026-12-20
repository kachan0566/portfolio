<?php

namespace Tests\Feature\Purchase;

use App\Models\Inventory\GreigeRoll;
use App\Models\Inventory\ProductRoll;
use App\Models\Master\Greige;
use App\Models\Purchase\PurchaseOrder;
use App\Models\Purchase\PurchaseOrderLine;
use App\Models\Receiving\Receiving;
use App\Models\Receiving\ReceivingLine;
use App\Services\Purchase\PurchaseOrderShowData;
use App\Support\Purchase\PurchaseOrderType;
use Database\Seeders\MasterCatalogSeeder;
use Database\Seeders\MasterFoundationSeeder;
use Database\Seeders\OrderSeeder;
use Database\Seeders\PurchaseOrderSeeder;
use Database\Seeders\ReceivingSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PurchaseOrderShowTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(MasterFoundationSeeder::class);
        $this->seed(MasterCatalogSeeder::class);
        $this->seed(OrderSeeder::class);
        $this->seed(PurchaseOrderSeeder::class);
        $this->seed(ReceivingSeeder::class);
    }

    public function test_product_show_displays_order_lines_receiving_summary_and_roll_detail(): void
    {
        $po = PurchaseOrder::query()->where('code', 'PO-2606-001')->first();
        $this->assertNotNull($po);

        $response = $this->get(route('purchases.show', $po->id));

        $response->assertOk();
        $response->assertSee('発注情報', false);
        $response->assertSee('発注内容', false);
        $response->assertSee('入荷状況', false);
        $response->assertSee('発注明細行', false);
        $response->assertSee('発注反数', false);
        $response->assertSee('入荷済反数', false);
        $response->assertSee('残反数', false);
        $response->assertSee('実測m', false);
        $response->assertDontSee('反明細（染め上がり実測）', false);
    }

    public function test_single_line_product_show_still_displays_order_lines_table(): void
    {
        $po = PurchaseOrder::query()->where('code', 'PO-2606-001')->first();
        $this->assertNotNull($po);
        $this->assertSame(1, $po->lines()->count());

        $response = $this->get(route('purchases.show', $po->id));

        $response->assertOk();
        $response->assertSee('発注内容', false);
    }

    public function test_multi_line_product_show_displays_all_skus(): void
    {
        $po = PurchaseOrder::query()->create([
            'code' => 'PO-P-SHOW-001',
            'type' => PurchaseOrderType::PRODUCT,
            'status' => 'ordered',
            'supplier_id' => 6,
            'ship_to_id' => 4,
            'order_date' => '2026-06-25',
            'due_date' => '2026-07-01',
        ]);

        PurchaseOrderLine::query()->create([
            'purchase_order_id' => $po->id,
            'line_no' => 1,
            'product_id' => 6,
            'qty_tan' => 2,
            'qty_meters' => 100,
            'received_qty_tan' => 1,
            'received_qty_m' => 50,
        ]);
        PurchaseOrderLine::query()->create([
            'purchase_order_id' => $po->id,
            'line_no' => 2,
            'product_id' => 7,
            'qty_tan' => 1,
            'qty_meters' => 50,
            'received_qty_tan' => 0,
            'received_qty_m' => 0,
        ]);

        $receiving = Receiving::query()->create([
            'code' => 'RCV-P-SHOW-001',
            'received_date' => '2026-06-28',
        ]);
        $receivingLine = ReceivingLine::query()->create([
            'receiving_id' => $receiving->id,
            'purchase_order_line_id' => $po->lines()->where('line_no', 1)->value('id'),
            'line_no' => 1,
            'qty_tan' => 1,
            'qty_m' => 50,
        ]);

        ProductRoll::query()->create([
            'code' => 'P-SHOW-ROLL-01',
            'product_id' => 6,
            'purchase_order_id' => $po->id,
            'receiving_line_id' => $receivingLine->id,
            'tan_qty' => 1,
            'actual_qty_m' => 49.5,
            'nominal_meters' => 50,
            'status' => ProductRoll::STATUS_IN_STOCK,
            'received_date' => '2026-06-28',
        ]);

        $response = $this->get(route('purchases.show', $po->id));

        $response->assertOk();
        $response->assertSee('P-SHOW-ROLL-01', false);
        $response->assertSee('49.5m', false);
        $response->assertSee('残反数', false);
    }

    public function test_show_data_service_builds_per_sku_receiving_summary(): void
    {
        $po = PurchaseOrder::query()->create([
            'code' => 'PO-P-SHOW-002',
            'type' => PurchaseOrderType::PRODUCT,
            'status' => 'ordered',
            'supplier_id' => 6,
            'ship_to_id' => 4,
            'order_date' => '2026-06-25',
            'due_date' => '2026-07-01',
        ]);

        PurchaseOrderLine::query()->create([
            'purchase_order_id' => $po->id,
            'line_no' => 1,
            'product_id' => 6,
            'qty_tan' => 2,
            'qty_meters' => 100,
            'received_qty_tan' => 1,
            'received_qty_m' => 50,
        ]);

        $po->load(['lines.material', 'lines.greige', 'lines.product.greige']);
        $summary = PurchaseOrderShowData::receivingBySku($po);

        $this->assertCount(1, $summary);
        $this->assertSame(2.0, $summary[0]['ordered_tan']);
        $this->assertSame(1.0, $summary[0]['received_tan']);
        $this->assertSame(50.0, (float) $summary[0]['received_m']);
        $this->assertSame(1.0, $summary[0]['remaining_tan']);
    }

    public function test_greige_show_displays_greige_sku_and_tan_columns(): void
    {
        $po = PurchaseOrder::query()->where('code', 'PO-G-2606-001')->first();
        $this->assertNotNull($po);

        $response = $this->get(route('purchases.show', $po->id));

        $response->assertOk();
        $response->assertSee('生機品番', false);
        $response->assertSee('発注反数', false);
        $response->assertDontSee('反明細（織り上がり実測）', false);
    }

    /**
     * 生機の保存メートルが0でも、明細ごとの反数 × m/反で発注数量KPIを出すことを確認する。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_greige_show_kpi_fills_meters_from_tan_when_qty_meters_is_zero(): void
    {
        $seed = PurchaseOrder::query()->where('code', 'PO-G-2606-001')->first();
        $this->assertNotNull($seed);

        $greigeA = Greige::query()->create([
            'sku' => 'KB-KPI-A',
            'name' => 'KPI用生機A',
            'category' => '生地',
            'unit' => '反',
            'meters_per_tan' => 40,
        ]);
        $greigeB = Greige::query()->create([
            'sku' => 'KB-KPI-B',
            'name' => 'KPI用生機B',
            'category' => '生地',
            'unit' => '反',
            'meters_per_tan' => 100,
        ]);

        $po = PurchaseOrder::query()->create([
            'code' => 'PO-G-KPI-001',
            'type' => PurchaseOrderType::GREIGE,
            'status' => 'ordered',
            'supplier_id' => $seed->supplier_id,
            'ship_to_id' => $seed->ship_to_id,
            'order_date' => '2026-12-01',
            'due_date' => '2026-12-20',
        ]);
        PurchaseOrderLine::query()->create([
            'purchase_order_id' => $po->id,
            'line_no' => 1,
            'greige_id' => $greigeA->id,
            'qty_tan' => 10,
            'meters_per_tan' => 40,
            'qty_meters' => 0,
        ]);
        PurchaseOrderLine::query()->create([
            'purchase_order_id' => $po->id,
            'line_no' => 2,
            'greige_id' => $greigeB->id,
            'qty_tan' => 8,
            'meters_per_tan' => 100,
            'qty_meters' => 0,
        ]);

        $po = $po->fresh(['lines.greige']);
        $display = $po->toDisplayObject();
        $this->assertSame(18.0, (float) $display->qty_tan);
        $this->assertSame(1200.0, (float) $display->qty_meters);

        $lineRows = $po->toDisplayObjects();
        $this->assertSame(400.0, (float) $lineRows[0]->qty_meters);
        $this->assertSame(800.0, (float) $lineRows[1]->qty_meters);

        $response = $this->get(route('purchases.show', $po->id));
        $response->assertOk();
        $response->assertSee('1,200m', false);
        $response->assertDontSee('0反 / 0m', false);
    }

    public function test_yarn_show_displays_kg_columns(): void
    {
        $po = PurchaseOrder::query()->where('type', PurchaseOrderType::YARN)->first();
        $this->assertNotNull($po);

        $response = $this->get(route('purchases.show', $po->id));

        $response->assertOk();
        $response->assertSee('糸品番', false);
        $response->assertSee('発注kg', false);
        $response->assertSee('入荷済kg', false);
    }

    public function test_yarn_received_detail_shows_receiving_lines(): void
    {
        $po = PurchaseOrder::query()->where('type', PurchaseOrderType::YARN)->first();
        $this->assertNotNull($po);

        $line = $po->lines()->first();
        $this->assertNotNull($line);

        $receiving = Receiving::query()->create([
            'code' => 'RCV-Y-SHOW-001',
            'received_date' => '2026-06-20',
        ]);

        ReceivingLine::query()->create([
            'receiving_id' => $receiving->id,
            'purchase_order_line_id' => $line->id,
            'line_no' => 1,
            'qty_kg' => 12.5,
        ]);

        $response = $this->get(route('purchases.show', $po->id));

        $response->assertOk();
        $response->assertSee('RCV-Y-SHOW-001', false);
        $response->assertSee('12.50 kg', false);
    }

    public function test_greige_received_detail_shows_roll_rows(): void
    {
        $po = PurchaseOrder::query()->where('code', 'PO-G-2606-001')->first();
        $this->assertNotNull($po);

        $line = $po->lines()->first();
        $this->assertNotNull($line);

        $receiving = Receiving::query()->create([
            'code' => 'RCV-G-SHOW-001',
            'received_date' => '2026-06-18',
        ]);
        $receivingLine = ReceivingLine::query()->create([
            'receiving_id' => $receiving->id,
            'purchase_order_line_id' => $line->id,
            'line_no' => 1,
            'qty_tan' => 1,
            'qty_m' => 99,
        ]);

        GreigeRoll::query()->create([
            'code' => 'G-SHOW-ROLL-01',
            'greige_id' => $line->greige_id,
            'purchase_order_id' => $po->id,
            'receiving_line_id' => $receivingLine->id,
            'tan_qty' => 1,
            'actual_qty_m' => 98.5,
            'nominal_meters' => 100,
            'status' => GreigeRoll::STATUS_IN_STOCK,
            'received_date' => '2026-06-18',
        ]);

        $response = $this->get(route('purchases.show', $po->id));

        $response->assertOk();
        $response->assertSee('G-SHOW-ROLL-01', false);
        $response->assertSee('98.5m', false);
    }

    /**
     * 生機が足りない製品発注の詳細が、m ではなく反数で不足を表示することを確認する。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_product_show_reports_greige_shortage_in_tan(): void
    {
        $po = PurchaseOrder::query()->create([
            'code' => 'PO-P-SHOW-SHORT-001',
            'type' => PurchaseOrderType::PRODUCT,
            'status' => 'ordered',
            'supplier_id' => 6,
            'ship_to_id' => 4,
            'order_date' => '2026-06-25',
            'due_date' => '2026-07-01',
        ]);
        PurchaseOrderLine::query()->create([
            'purchase_order_id' => $po->id,
            'line_no' => 1,
            'product_id' => 1,
            'qty_tan' => 999,
            'qty_meters' => 49950,
            'received_qty_tan' => 0,
            'received_qty_m' => 0,
        ]);

        $response = $this->get(route('purchases.show', $po->id));

        $response->assertOk();
        $response->assertSee('材料が不足しています', false);
        $response->assertSee('反 不足しています', false);
        $response->assertDontSee('m 不足しています', false);
    }
}
