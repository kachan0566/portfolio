<?php

namespace Tests\Feature\Purchase;

use App\Models\Purchase\GreigeProductionStart;
use App\Models\Purchase\GreigeProductionStartLine;
use App\Models\Yarn\YarnAllocation;
use App\Models\Yarn\YarnStockMovement;
use App\Support\Yarn\YarnMovementReference;
use App\Support\Yarn\YarnMovementType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * IT1-01: 開始画面を開いてから登録し、選んだ明細だけが残ることを確認する。
 */
class GreigeProductionStartScreenToStoreIntegrationTest extends TestCase
{
    use RefreshDatabase;
    use PreparesGreigeProductionStartOrders;
    use PreparesGreigeIntegrationTests;

    /** 成功時の案内 */
    private const SUCCESS_MESSAGE = '生産開始を登録しました。';

    /**
     * IT1-01: 開始画面から登録し、選んだ分だけ残る。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_start_screen_post_keeps_only_selected_line(): void
    {
        $order = $this->makeTwoLineGreigeForIntegration();
        $lineA = $order->lines[0];
        $lineB = $order->lines[1];
        $yarn = $this->attachSpecRecipeStockAndAllocation(
            $order,
            $lineA,
            10.000,
            10.000,
            'Y-IT1-X',
        );

        $start = $this->startFromScreen($order, [
            ['id' => (int) $lineA->id, 'qty' => '0.50', 'selected' => true],
            ['id' => (int) $lineB->id, 'qty' => '1.00', 'selected' => false],
        ]);

        $start['response']->assertRedirect(route('purchases.show', $order->id));
        $start['response']->assertSessionHas('success', self::SUCCESS_MESSAGE);

        $starts = GreigeProductionStart::query()->where('purchase_order_id', $order->id)->get();
        $this->assertCount(1, $starts);
        $this->assertSame($start['request_id'], $starts[0]->request_id);

        $startLines = GreigeProductionStartLine::query()
            ->where('greige_production_start_id', $starts[0]->id)
            ->get();
        $this->assertCount(1, $startLines);
        $this->assertSame((int) $lineA->id, (int) $startLines[0]->purchase_order_line_id);
        $this->assertSame('0.50', (string) $startLines[0]->qty_tan);
        $this->assertSame(0, GreigeProductionStartLine::query()
            ->where('purchase_order_line_id', $lineB->id)
            ->count());

        $consumption = YarnStockMovement::query()
            ->where('material_id', $yarn->id)
            ->where('movement_type', YarnMovementType::CONSUMPTION)
            ->get();
        $this->assertCount(1, $consumption);
        $this->assertSame(YarnMovementReference::GREIGE_PRODUCTION_START, $consumption[0]->reference_type);
        $this->assertSame((int) $starts[0]->id, (int) $consumption[0]->reference_id);
        $this->assertEqualsWithDelta(-5.000, (float) $consumption[0]->qty_kg, 0.0001);

        $allocation = YarnAllocation::query()
            ->where('purchase_order_id', $order->id)
            ->where('material_id', $yarn->id)
            ->first();
        $this->assertNotNull($allocation);
        $this->assertEqualsWithDelta(5.000, (float) $allocation->qty_kg, 0.0001);
        $this->assertSame(0, YarnAllocation::query()
            ->where('purchase_order_id', $order->id)
            ->where('material_id', '!=', $yarn->id)
            ->count());
    }
}
