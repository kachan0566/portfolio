<?php

namespace Tests\Feature\Purchase;

use App\Models\Master\Greige;
use App\Models\Master\Material;
use App\Models\Purchase\GreigeProductionStart;
use App\Models\Purchase\GreigeProductionStartLine;
use App\Models\Purchase\PurchaseOrder;
use App\Models\Recipe\GreigeRecipe;
use App\Models\Recipe\GreigeRecipeLine;
use App\Models\Yarn\YarnAllocation;
use App\Models\Yarn\YarnStockMovement;
use App\Services\Yarn\YarnStockMovementRecorder;
use App\Support\Yarn\YarnInventory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * NF-01-01: 開始の途中失敗で、一部だけ更新された状態を残さない。
 *
 * 引当不足の D（S2-05-06）は代用しない。入荷の途中失敗は S3-03-07 と共用し、ここでは見ない。
 */
class GreigeProductionStartMidPersistFailureTest extends TestCase
{
    use RefreshDatabase;
    use PreparesGreigeProductionStartOrders;

    /** A の上部一文。途中失敗の D では出さない */
    private const A_HEADER = '入力内容に不備があります。今回の登録は全件中止されました。';

    /** B の案内。途中失敗の D では出さない */
    private const B_MESSAGE = '糸在庫が不足しています';

    /** D の上部一文。⑤と同じ */
    private const D_HEADER = '登録できませんでした。内容は変わっていません。もう一度「生産開始登録」を押してください。';

    /** 成功時の案内。途中失敗では出さない */
    private const SUCCESS_MESSAGE = '生産開始を登録しました。';

    /**
     * NF-01-01: 引当を更新した直後、保存確定前に失敗させても処理前のままにする。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_rolls_back_when_failure_occurs_after_allocation_update(): void
    {
        $prepared = $this->makeOneLineNeeded5Kg();
        $order = $prepared['order'];
        $before = $this->dataSnapshot($prepared['yarn']);
        $reachedFailPoint = false;

        YarnAllocation::saved(function () use (&$reachedFailPoint): void {
            static $once = false;
            if ($once) {
                return;
            }
            $once = true;
            $reachedFailPoint = true;
            throw new \RuntimeException('test: stop after allocation update before commit');
        });

        try {
            $response = $this->from($this->startUrl($order))
                ->post(
                    $this->startStoreUrl($order),
                    $this->selectedLineBody($order, '0.50', self::REQUEST_ID_P),
                );
        } finally {
            YarnAllocation::getEventDispatcher()->forget('eloquent.saved: '.YarnAllocation::class);
        }

        $this->assertTrue($reachedFailPoint, '引当を更新した直後の失敗位置に到達していない');
        $response->assertOk();
        $html = $response->getContent();
        $this->assertStringContainsString(self::D_HEADER, $html);
        $this->assertStringNotContainsString(self::SUCCESS_MESSAGE, $html);
        $this->assertStringNotContainsString(self::A_HEADER, $html);
        $this->assertStringNotContainsString(self::B_MESSAGE, $html);
        $this->assertStringNotContainsString('field-error', $html);
        $this->assertStringNotContainsString('必要糸量', $html);
        $this->assertStringContainsString('value="'.self::REQUEST_ID_P.'"', $html);
        $this->assertStringContainsString('value="0.50"', $html);
        $this->assertMatchesRegularExpression('/name="lines\[0\]\[selected\]"[^>]*checked/', $html);
        $this->assertSame($before, $this->dataSnapshot($prepared['yarn']));
    }

    /**
     * ⑤の「1明細・必要5kg」を返す。開始実績は無い。
     *
     * @return array{order: PurchaseOrder, yarn: Material}  発注とレシピの糸
     */
    private function makeOneLineNeeded5Kg(): array
    {
        $order = $this->makeGreigeOrder();
        $line = $order->lines[0];
        $line->meters_per_tan = 40;
        $line->save();
        $line->greige->meters_per_tan = 100;
        $line->greige->save();

        $yarn = Material::query()->create([
            'sku' => 'Y-NF01-'.bin2hex(random_bytes(3)),
            'type' => Material::TYPE_YARN,
            'name' => 'テスト糸',
            'unit' => 'kg',
        ]);
        $this->attachRecipe($line->greige, 0.2500, [
            ['material' => $yarn, 'qty_per_m' => 0.2000],
        ]);
        YarnStockMovementRecorder::recordAdjustment(
            (int) $yarn->id,
            10.000,
            '2026-12-01',
        );
        YarnAllocation::query()->create([
            'purchase_order_id' => $order->id,
            'material_id' => $yarn->id,
            'qty_kg' => 10.000,
        ]);

        return [
            'order' => $order->fresh(['lines.greige']),
            'yarn' => $yarn,
        ];
    }

    /**
     * 生機にレシピと糸の行を付ける。
     *
     * @param  Greige  $greige  明細の生機
     * @param  float  $lossRate  ロス率
     * @param  list<array{material: Material, qty_per_m: float}>  $lines  糸と 1m あたり kg
     * @return GreigeRecipe  保存したレシピ
     */
    private function attachRecipe(Greige $greige, float $lossRate, array $lines): GreigeRecipe
    {
        $recipe = GreigeRecipe::query()->create([
            'greige_id' => $greige->id,
            'loss_rate' => $lossRate,
            'weaving_cost' => 100,
        ]);
        foreach ($lines as $line) {
            GreigeRecipeLine::query()->create([
                'greige_recipe_id' => $recipe->id,
                'material_id' => $line['material']->id,
                'qty_per_m' => $line['qty_per_m'],
            ]);
        }

        return $recipe;
    }

    /**
     * 1明細を選んだ正常な送信本文を返す。
     *
     * @param  PurchaseOrder  $order  明細が1件以上ある発注
     * @param  string  $qty  今回開始
     * @param  string  $requestId  印
     * @return array<string, mixed> POST 本文
     */
    private function selectedLineBody(PurchaseOrder $order, string $qty, string $requestId): array
    {
        return [
            'request_id' => $requestId,
            'lines' => [
                [
                    'purchase_order_line_id' => (int) $order->lines->first()->id,
                    'qty_tan' => $qty,
                    'selected' => '1',
                ],
            ],
        ];
    }

    /**
     * 開始登録・実績・消費・引当・現在庫を、処理前後の比較用に返す。
     *
     * @param  Material  $yarn  ⑤の糸X。現在庫の比較に使う
     * @return array<string, mixed>  件数と対象行の値
     */
    private function dataSnapshot(Material $yarn): array
    {
        return [
            'starts' => GreigeProductionStart::query()->orderBy('id')->get(['id', 'request_id', 'purchase_order_id'])->toArray(),
            'start_lines' => GreigeProductionStartLine::query()->orderBy('id')->get(['id', 'greige_production_start_id', 'purchase_order_line_id', 'qty_tan'])->toArray(),
            'movements' => YarnStockMovement::query()->orderBy('id')->get(['id', 'material_id', 'qty_kg'])->toArray(),
            'allocations' => YarnAllocation::query()->orderBy('id')->get(['id', 'purchase_order_id', 'material_id', 'qty_kg'])->toArray(),
            'stock_kg' => YarnInventory::effectiveStockKg((int) $yarn->id),
        ];
    }
}
