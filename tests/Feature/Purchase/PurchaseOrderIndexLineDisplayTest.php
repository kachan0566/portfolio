<?php

namespace Tests\Feature\Purchase;

use App\Models\Master\Product;
use App\Models\Purchase\PurchaseOrder;
use App\Models\Purchase\PurchaseOrderLine;
use App\Services\Receiving\ReceivingRegistrar;
use App\Support\Purchase\PurchaseOrderStages;
use App\Support\Purchase\PurchaseOrderType;
use App\Support\Qty\QtyHelper;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Database\Seeders\MasterCatalogSeeder;
use Database\Seeders\MasterFoundationSeeder;
use Database\Seeders\OrderSeeder;
use Database\Seeders\PurchaseOrderSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PurchaseOrderIndexLineDisplayTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(MasterFoundationSeeder::class);
        $this->seed(MasterCatalogSeeder::class);
        $this->seed(OrderSeeder::class);
        $this->seed(PurchaseOrderSeeder::class);
    }

    public function test_index_shows_one_row_for_multi_line_purchase(): void
    {
        $po = PurchaseOrder::query()->create([
            'code' => 'PO-P-INDEX-001',
            'type' => PurchaseOrderType::PRODUCT,
            'status' => 'ordered',
            'supplier_id' => 6,
            'ship_to_id' => 4,
            'order_date' => '2026-06-01',
            'due_date' => '2026-06-30',
        ]);

        PurchaseOrderLine::query()->create([
            'purchase_order_id' => $po->id,
            'line_no' => 1,
            'product_id' => 6,
            'qty_tan' => 2,
            'qty_meters' => 100,
            'stage' => PurchaseOrderStages::PRODUCT_DYEING,
        ]);
        PurchaseOrderLine::query()->create([
            'purchase_order_id' => $po->id,
            'line_no' => 2,
            'product_id' => 7,
            'qty_tan' => 1,
            'qty_meters' => 50,
            'stage' => PurchaseOrderStages::PRODUCT_DYEING,
        ]);

        $product6Sku = Product::query()->find(6)?->sku;
        $product7Sku = Product::query()->find(7)?->sku;
        $this->assertNotNull($product6Sku);
        $this->assertNotNull($product7Sku);

        $response = $this->get(route('purchases.index'));

        $response->assertOk();
        $html = $response->getContent();
        $this->assertSame(1, substr_count($html, '>PO-P-INDEX-001</a>'));
        $rowHtml = $this->indexRowHtmlByCode($html, 'PO-P-INDEX-001');
        $this->assertStringContainsString('<div>'.$product6Sku.'</div>', $rowHtml);
        $this->assertStringContainsString('<div>'.$product7Sku.'</div>', $rowHtml);
        $response->assertSee('name="expected_arrival_date"', false);
        $response->assertSee('name="arrival_memo"', false);
    }

    public function test_index_shows_one_order_stage_when_only_one_line_received(): void
    {
        $po = PurchaseOrder::query()->create([
            'code' => 'PO-P-INDEX-002',
            'type' => PurchaseOrderType::PRODUCT,
            'status' => 'partial',
            'supplier_id' => 6,
            'ship_to_id' => 4,
            'order_date' => '2026-06-01',
            'due_date' => '2026-06-30',
        ]);

        $line1 = PurchaseOrderLine::query()->create([
            'purchase_order_id' => $po->id,
            'line_no' => 1,
            'product_id' => 6,
            'qty_tan' => 2,
            'qty_meters' => 100,
            'received_qty_tan' => 0,
            'received_qty_m' => 0,
            'stage' => PurchaseOrderStages::PRODUCT_DYEING,
        ]);
        PurchaseOrderLine::query()->create([
            'purchase_order_id' => $po->id,
            'line_no' => 2,
            'product_id' => 7,
            'qty_tan' => 1,
            'qty_meters' => 50,
            'received_qty_tan' => 0,
            'received_qty_m' => 0,
            'stage' => PurchaseOrderStages::PRODUCT_DYEING,
        ]);

        $qty = 20;
        ReceivingRegistrar::register($po->id, '2026-07-10', PurchaseOrderType::PRODUCT, [
            [
                'purchase_order_line_id' => $line1->id,
                'qty_tan' => QtyHelper::tanCount($qty, 6),
                'qty_meters' => $qty,
                'roll_lines' => [['tan_qty' => QtyHelper::tanCount($qty, 6), 'actual_qty_m' => (float) $qty]],
            ],
        ]);

        $response = $this->get(route('purchases.index'));

        $response->assertOk();
        $rowHtml = $this->indexRowHtmlByCode((string) $response->getContent(), 'PO-P-INDEX-002');
        $this->assertStringContainsString(
            PurchaseOrderStages::PRODUCT_IN_STOCK.PurchaseOrderStages::PARTIAL_SUFFIX,
            $rowHtml,
        );
        $this->assertStringNotContainsString(PurchaseOrderStages::PRODUCT_DYEING, $rowHtml);
    }

    public function test_index_filters_by_line_sku(): void
    {
        $po = PurchaseOrder::query()->create([
            'code' => 'PO-P-INDEX-003',
            'type' => PurchaseOrderType::PRODUCT,
            'status' => 'ordered',
            'supplier_id' => 6,
            'ship_to_id' => 4,
            'order_date' => '2026-06-01',
            'due_date' => '2026-06-30',
        ]);

        PurchaseOrderLine::query()->create([
            'purchase_order_id' => $po->id,
            'line_no' => 1,
            'product_id' => 6,
            'qty_meters' => 100,
        ]);
        PurchaseOrderLine::query()->create([
            'purchase_order_id' => $po->id,
            'line_no' => 2,
            'product_id' => 7,
            'qty_meters' => 50,
        ]);

        $product6Sku = \App\Models\Master\Product::query()->find(6)?->sku;
        $this->assertNotNull($product6Sku);

        $response = $this->get(route('purchases.index', ['sku' => $product6Sku]));

        $response->assertOk();
        $response->assertSee('PO-P-INDEX-003', false);
        $response->assertSee($product6Sku, false);
    }

    public function test_index_shows_purchase_code_link(): void
    {
        $response = $this->get(route('purchases.index'));

        $response->assertOk();
        $response->assertSee('PO-2606-001', false);
        $response->assertSee('発注一覧', false);
        $response->assertSee(route('purchases.show', 1, false), false);
    }

    public function test_update_saves_per_line_manual_stage(): void
    {
        $po = PurchaseOrder::query()->create([
            'code' => 'PO-P-INDEX-004',
            'type' => PurchaseOrderType::PRODUCT,
            'status' => 'ordered',
            'supplier_id' => 6,
            'ship_to_id' => 4,
            'order_date' => '2026-06-01',
            'due_date' => '2026-06-30',
        ]);

        $line1 = PurchaseOrderLine::query()->create([
            'purchase_order_id' => $po->id,
            'line_no' => 1,
            'product_id' => 6,
            'qty_meters' => 100,
        ]);
        $line2 = PurchaseOrderLine::query()->create([
            'purchase_order_id' => $po->id,
            'line_no' => 2,
            'product_id' => 7,
            'qty_meters' => 50,
            'stage' => PurchaseOrderStages::PRODUCT_DYEING,
        ]);

        $response = $this->put(route('purchases.update', $po->id), [
            'supplier_id' => 6,
            'ship_to_id' => 4,
            'order_date' => '2026-06-01',
            'due_date' => '2026-06-30',
            'status' => 'ordered',
            'arrival_memo' => '',
            'line_stages' => [
                (string) $line2->id => PurchaseOrderStages::PRODUCT_DYEING,
            ],
        ]);

        $response->assertRedirect(route('purchases.show', $po->id));
        $line2->refresh();
        $this->assertSame(PurchaseOrderStages::PRODUCT_DYEING, $line2->stage);

        $index = $this->get(route('purchases.index'));
        $index->assertSee(PurchaseOrderStages::PRODUCT_DYEING, false);
        $this->assertNotNull($line1->fresh());
    }

    /**
     * 発注番号の一覧行の HTML を返す。
     *
     * @param  string  $html  発注一覧の HTML
     * @param  string  $code  発注番号
     * @return string  その行の HTML
     */
    private function indexRowHtmlByCode(string $html, string $code): string
    {
        $document = new DOMDocument();
        $loaded = $document->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NOERROR);
        $this->assertTrue($loaded);
        $xpath = new DOMXPath($document);
        $row = $xpath->query('//a[normalize-space()="'.$code.'"]/ancestor::tr[1]')->item(0);
        $this->assertInstanceOf(DOMElement::class, $row, '発注番号 '.$code.' の行がない');

        return $row->ownerDocument?->saveHTML($row) ?? '';
    }
}
