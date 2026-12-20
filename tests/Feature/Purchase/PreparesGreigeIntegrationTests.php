<?php

namespace Tests\Feature\Purchase;

use App\Models\Master\Material;
use App\Models\Purchase\PurchaseOrder;
use App\Models\Purchase\PurchaseOrderLine;
use App\Models\Recipe\GreigeRecipe;
use App\Models\Recipe\GreigeRecipeLine;
use App\Models\Yarn\YarnAllocation;
use App\Services\Yarn\YarnStockMovementRecorder;
use App\Support\Purchase\PurchaseOrderStatus;
use App\Support\Purchase\PurchaseOrderType;
use Illuminate\Testing\TestResponse;

/**
 * 結合テスト（IT1 / IT3 / IT5）とシステムテスト（ST-01 / ST-02）で、開始画面を開いてから登録する準備を共用する。
 *
 * 開始の記録は表に直接入れない。画面の request_id で POST する。
 */
trait PreparesGreigeIntegrationTests
{
    /**
     * 開始画面 HTML から印 request_id を取り出す。
     *
     * @param  string  $html  GET した開始画面
     * @return string  画面が出した UUID
     */
    private function requestIdFromStartHtml(string $html): string
    {
        $matched = preg_match('/name="request_id" value="([^"]+)"/', $html, $matches);
        $this->assertSame(1, $matched, '開始画面の request_id が見つからない');

        return $matches[1];
    }

    /**
     * 開始登録の POST 本文を作る。表示用の数量は付けない。
     *
     * @param  list<array{id: int, qty: mixed, selected?: bool}>  $lines  画面の行順
     * @param  string  $requestId  画面の印
     * @return array<string, mixed> POST する配列
     */
    private function startPostBody(array $lines, string $requestId): array
    {
        $rows = [];
        foreach ($lines as $index => $line) {
            $row = [
                'purchase_order_line_id' => $line['id'],
                'qty_tan' => $line['qty'],
            ];
            if (($line['selected'] ?? false) === true) {
                $row['selected'] = '1';
            }
            $rows[$index] = $row;
        }

        return [
            'request_id' => $requestId,
            'lines' => $rows,
        ];
    }

    /**
     * 開始画面を開き、画面の印で登録する。
     *
     * @param  PurchaseOrder  $order  対象の生機発注
     * @param  list<array{id: int, qty: mixed, selected?: bool}>  $lines  選ぶ／外す行
     * @return array{request_id: string, response: TestResponse}  使った印と POST の応答
     */
    private function startFromScreen(PurchaseOrder $order, array $lines): array
    {
        $screen = $this->get($this->startUrl($order));
        $screen->assertOk();
        $requestId = $this->requestIdFromStartHtml($screen->getContent());
        $response = $this->post($this->startStoreUrl($order), $this->startPostBody($lines, $requestId));

        return [
            'request_id' => $requestId,
            'response' => $response,
        ];
    }

    /**
     * 明細の長さを仕様の 40 m/反にする。
     *
     * makeOrder の初期値は 100 のため、結合の手計算に合わせて上書きする。
     *
     * @param  PurchaseOrder  $order  対象発注
     * @return void 明細の meters_per_tan を更新する
     */
    private function setLineMetersTo40(PurchaseOrder $order): void
    {
        foreach ($order->lines as $line) {
            $line->update(['meters_per_tan' => 40]);
        }
        $order->unsetRelation('lines');
        $order->load('lines.greige');
    }

    /**
     * 仕様のレシピ（0.2000 kg/m・ロス率 0.2500）と実在庫・引当を、指定明細の生機へ付ける。
     *
     * @param  PurchaseOrder  $order  引当を付ける発注
     * @param  PurchaseOrderLine  $line  レシピを付ける明細
     * @param  float  $stockKg  実在庫 kg
     * @param  float  $allocationKg  対象発注の引当 kg
     * @param  string  $yarnSku  糸品番
     * @return Material  付けた糸
     */
    private function attachSpecRecipeStockAndAllocation(
        PurchaseOrder $order,
        PurchaseOrderLine $line,
        float $stockKg,
        float $allocationKg,
        string $yarnSku,
    ): Material {
        $greige = $line->greige;
        $this->assertNotNull($greige);

        $yarn = Material::query()->create([
            'sku' => $yarnSku,
            'type' => Material::TYPE_YARN,
            'name' => '結合テスト糸',
            'unit' => 'kg',
        ]);
        $recipe = GreigeRecipe::query()->create([
            'greige_id' => $greige->id,
            'loss_rate' => 0.2500,
            'weaving_cost' => 100,
        ]);
        GreigeRecipeLine::query()->create([
            'greige_recipe_id' => $recipe->id,
            'material_id' => $yarn->id,
            'qty_per_m' => 0.2000,
        ]);
        YarnStockMovementRecorder::recordAdjustment((int) $yarn->id, $stockKg, '2026-12-01');
        YarnAllocation::query()->create([
            'purchase_order_id' => $order->id,
            'material_id' => $yarn->id,
            'qty_kg' => $allocationKg,
        ]);

        return $yarn;
    }

    /**
     * 仕様の「画面から登録する2明細」「開始してから入荷する2明細」の発注を作る。
     *
     * A は発注 10.00、B は 8.00。長さは 40。開始実績は置かない。
     *
     * @return PurchaseOrder  明細と生機マスタを読み込んだ発注
     */
    private function makeTwoLineGreigeForIntegration(): PurchaseOrder
    {
        $order = $this->makeOrder(PurchaseOrderType::GREIGE, PurchaseOrderStatus::ORDERED, [
            ['qty_tan' => '10.00'],
            ['qty_tan' => '8.00'],
        ]);
        $this->setLineMetersTo40($order);

        return $order;
    }
}
