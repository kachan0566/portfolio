<?php

namespace Tests\Mysql;

use App\Models\Master\Greige;
use App\Models\Master\Material;
use App\Models\Purchase\PurchaseOrder;
use App\Models\Recipe\GreigeRecipe;
use App\Models\Recipe\GreigeRecipeLine;
use App\Models\Yarn\YarnAllocation;
use App\Services\Yarn\YarnStockMovementRecorder;

/**
 * NF-01-03〜05 の検証用MySQLテストで使う、⑤の「1明細・必要5kg」と同時開始2件。
 */
trait PreparesNf01MysqlScenarios
{
    /**
     * ⑤の「1明細・必要5kg」を返す。開始実績は無い。実在庫は 10.000 kg。
     *
     * @param  float  $stockKg  糸Xの実在庫
     * @return array{order: PurchaseOrder, yarn: Material}  発注とレシピの糸
     */
    private function makeOneLineNeeded5Kg(float $stockKg = 10.000): array
    {
        $order = $this->makeGreigeOrder();
        $line = $order->lines[0];
        $line->meters_per_tan = 40;
        $line->save();
        $line->greige->meters_per_tan = 100;
        $line->greige->save();

        $yarn = $this->createYarnX();
        $this->attachRecipe($line->greige, $yarn);
        YarnStockMovementRecorder::recordAdjustment(
            (int) $yarn->id,
            $stockKg,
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
     * 同時開始2件を返す。品番は別。糸Xの実在庫は 7.000 kg。引当は各 10.000 kg。
     *
     * @return array{order_a: PurchaseOrder, order_b: PurchaseOrder, yarn: Material}  発注A・Bと糸X
     */
    private function makeConcurrentStartPair(): array
    {
        $yarn = $this->createYarnX();
        YarnStockMovementRecorder::recordAdjustment(
            (int) $yarn->id,
            7.000,
            '2026-12-01',
        );

        $orderA = $this->makeLength40GreigeWithYarn($yarn);
        $orderB = $this->makeLength40GreigeWithYarn($yarn);

        return [
            'order_a' => $orderA,
            'order_b' => $orderB,
            'yarn' => $yarn,
        ];
    }

    /**
     * 長さ40・必要5kgの生機発注を1件作り、糸Xの引当 10.000 kg を付ける。
     *
     * @param  Material  $yarn  共通の糸X
     * @return PurchaseOrder  明細と生機マスタを読み込んだ発注
     */
    private function makeLength40GreigeWithYarn(Material $yarn): PurchaseOrder
    {
        $order = $this->makeGreigeOrder();
        $line = $order->lines[0];
        $line->meters_per_tan = 40;
        $line->save();
        $line->greige->meters_per_tan = 100;
        $line->greige->save();
        $this->attachRecipe($line->greige, $yarn);
        YarnAllocation::query()->create([
            'purchase_order_id' => $order->id,
            'material_id' => $yarn->id,
            'qty_kg' => 10.000,
        ]);

        return $order->fresh(['lines.greige']);
    }

    /**
     * テスト用の糸Xを1件作る。
     *
     * @return Material  保存した糸
     */
    private function createYarnX(): Material
    {
        return Material::query()->create([
            'sku' => 'Y-NF-X-'.bin2hex(random_bytes(3)),
            'type' => Material::TYPE_YARN,
            'name' => 'テスト糸X',
            'unit' => 'kg',
        ]);
    }

    /**
     * 生機に、必要5kgになるレシピを付ける。
     *
     * @param  Greige  $greige  明細の生機
     * @param  Material  $yarn  糸X
     * @return GreigeRecipe  保存したレシピ
     */
    private function attachRecipe(Greige $greige, Material $yarn): GreigeRecipe
    {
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

        return $recipe;
    }

    /**
     * 1明細を選んだ開始 POST 本文を返す。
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
     * 開始登録の POST 先（パス）を返す。ワーカーは絶対URLではなくパスを使う。
     *
     * @param  PurchaseOrder  $order  対象発注
     * @return string  開始登録のパス
     */
    private function startStorePath(PurchaseOrder $order): string
    {
        return '/purchases/'.$order->id.'/greige-production-start';
    }
}
