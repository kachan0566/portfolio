<?php

namespace Tests\Unit;

use App\Models\Purchase\PurchaseOrder;
use App\Services\Fabric\TanRollRecorder;
use App\Support\Qty\FabricTanRoll;
use App\Support\Inventory\GreigeInventory;
use App\Support\Inventory\GreigeRoll;
use App\Support\Purchase\PurchaseOrderType;
use App\Support\Qty\QtyHelper;
use Database\Seeders\CostFoundationSeeder;
use Database\Seeders\MasterCatalogSeeder;
use Database\Seeders\MasterFoundationSeeder;
use Database\Seeders\OrderSeeder;
use Database\Seeders\PurchaseOrderSeeder;
use Database\Seeders\ReceivingSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class FabricTanRollTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(MasterFoundationSeeder::class);
        $this->seed(MasterCatalogSeeder::class);
        $this->seed(CostFoundationSeeder::class);
        $this->seed(OrderSeeder::class);
        $this->seed(PurchaseOrderSeeder::class);
        $this->seed(ReceivingSeeder::class);
    }

    public function test_seeder_creates_weaving_rolls_from_greige_receiving(): void
    {
        $rolls = FabricTanRoll::forPo(5);
        $this->assertGreaterThanOrEqual(2, $rolls->count());
        $this->assertSame(200.0, $rolls->sum(fn ($roll) => FabricTanRoll::actualMeters($roll)));
    }

    public function test_format_roll_shows_variance(): void
    {
        $roll = (object) [
            'nominal_meters' => 100,
            'weaving_meters' => 102.0,
            'dyeing_meters' => null,
        ];

        $this->assertStringContainsString('+2', QtyHelper::formatRoll($roll, true, null, 'KB-A'));
    }

    public function test_greige_inventory_uses_roll_actual_meters(): void
    {
        $inStockMeters = (int) GreigeRoll::stockMetersForSku('KB-T');
        $this->assertGreaterThan(0, $inStockMeters);

        $entry = GreigeInventory::entries()->firstWhere('po_id', 5);
        $this->assertNotNull($entry);
        $this->assertSame(200.0, (float) $entry->qty_meters);
        $this->assertGreaterThanOrEqual(0, $entry->roll_count);
    }

    public function test_record_weaving_completion_splits_actual_meters(): void
    {
        FabricTanRoll::replaceAll([]);

        $created = TanRollRecorder::recordWeavingCompletion(5, 'KB-T', 2, 198, '2026-06-20');
        $this->assertCount(2, $created);
        $this->assertSame(198.0, collect($created)->sum(fn ($roll) => FabricTanRoll::actualMeters($roll)));
    }

    /**
     * 生機反のコードは、全発注リストではなく対象発注の code から付ける。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_record_weaving_from_lines_uses_single_purchase_order_code(): void
    {
        $po = PurchaseOrder::query()->where('code', 'PO-G-2606-002')->firstOrFail();

        $created = TanRollRecorder::recordWeavingFromLines(
            (int) $po->id,
            'KB-T',
            [['tan_qty' => 1.0, 'actual_qty_m' => 98.0]],
            '2026-06-20',
        );

        $this->assertCount(1, $created);
        $this->assertStringStartsWith('KB-T-'.$po->code.'-', $created[0]->code);
    }

    /**
     * 製品反のコードも、対象発注の code から付ける。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_record_product_receiving_from_lines_uses_single_purchase_order_code(): void
    {
        $po = PurchaseOrder::query()
            ->where('type', PurchaseOrderType::PRODUCT)
            ->where('code', 'PO-2606-001')
            ->firstOrFail();
        $productId = (int) $po->lines()->value('product_id');

        $created = TanRollRecorder::recordProductReceivingFromLines(
            (int) $po->id,
            $productId,
            [['tan_qty' => 1.0, 'actual_qty_m' => 49.5]],
            '2026-06-20',
        );

        $this->assertNotEmpty($created);
        $this->assertStringContainsString('-'.$po->code.'-', $created[0]->code);
    }

    public function test_record_dyeing_completion_creates_product_rolls(): void
    {
        FabricTanRoll::replaceAll([]);
        TanRollRecorder::recordWeavingCompletion(5, 'KB-T', 2, 200, '2026-06-18');

        foreach (GreigeRoll::inStockForSku('KB-T') as $roll) {
            GreigeRoll::update((int) $roll->id, [
                'status' => GreigeRoll::STATUS_IN_DYEING,
            ]);
        }

        $result = TanRollRecorder::recordDyeingCompletion(2, 3, '2026-06-16');
        $this->assertGreaterThan(0, $result['total_meters']);
        $this->assertNotEmpty($result['product_rolls']);

        $productRolls = FabricTanRoll::forPo(2)->filter(fn ($r) => $r->stage === FabricTanRoll::STAGE_PRODUCT);
        $this->assertNotEmpty($productRolls);
    }
}
