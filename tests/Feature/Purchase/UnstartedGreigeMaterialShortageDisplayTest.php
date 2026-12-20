<?php

namespace Tests\Feature\Purchase;

use App\Models\Master\Greige;
use App\Models\Master\Material;
use App\Models\Purchase\PurchaseOrder;
use App\Models\Recipe\GreigeRecipe;
use App\Models\Recipe\GreigeRecipeLine;
use App\Models\Yarn\YarnAllocation;
use App\Services\Yarn\YarnStockMovementRecorder;
use App\Support\Purchase\PurchaseOrderStatus;
use App\Support\Purchase\PurchaseOrderType;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * 未開始の生機発注の材料不足表示が、従来の判定（現在庫＋発注残−別発注の引当）どおりであることを確認する。
 *
 * R-04-01。生産開始の「現在庫だけ」判定は使わない。一覧は品番で行を見分ける。
 */
class UnstartedGreigeMaterialShortageDisplayTest extends TestCase
{
    use RefreshDatabase;
    use PreparesGreigeProductionStartOrders;

    /** 従来判定なら足りる未開始の生機品番 */
    private const ENOUGH_SKU = 'G-R03-01';

    /** 従来判定でも足りない未開始の生機品番 */
    private const SHORT_SKU = 'G-R04-01';

    /**
     * R-04-01: 未開始の生機発注の材料不足が、従来の判定どおりに表示される。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_unstarted_greige_shortage_follows_traditional_availability(): void
    {
        $enough = $this->makeUnstartedGreigeWithTraditionalYarn(
            self::ENOUGH_SKU,
            'Y-R03-01',
            '1.00',
            10.000,
        );
        $short = $this->makeUnstartedGreigeWithTraditionalYarn(
            self::SHORT_SKU,
            'Y-R04-01',
            '2.00',
            20.000,
        );

        $index = $this->get(route('purchases.index'));
        $index->assertOk();
        $this->assertSame('—', $this->indexShortageLabel((string) $index->getContent(), self::ENOUGH_SKU));
        $this->assertSame('不足', $this->indexShortageLabel((string) $index->getContent(), self::SHORT_SKU));

        $enoughShow = $this->get(route('purchases.show', $enough->id));
        $enoughShow->assertOk();
        $this->assertSame('なし', $this->showShortageKpi((string) $enoughShow->getContent()));

        $shortShow = $this->get(route('purchases.show', $short->id));
        $shortShow->assertOk();
        $this->assertSame('あり', $this->showShortageKpi((string) $shortShow->getContent()));
    }

    /**
     * 従来の糸状態（現在庫 6kg・発注残 8kg・別発注の引当 2kg）と、未開始の正式な生機発注を返す。
     *
     * 糸は呼び出しごとに別品番にする。(a) と (b) を同時に置いても、互いの引当が判定に混ざらないためである。
     *
     * @param  string  $greigeSku  生機品番
     * @param  string  $yarnSku  糸品番
     * @param  string  $qtyTan  発注反数
     * @param  float  $ownAllocationKg  対象自身の引当 kg
     * @return PurchaseOrder  明細と生機マスタを読み込んだ発注
     */
    private function makeUnstartedGreigeWithTraditionalYarn(
        string $greigeSku,
        string $yarnSku,
        string $qtyTan,
        float $ownAllocationKg,
    ): PurchaseOrder {
        $yarn = Material::query()->create([
            'sku' => $yarnSku,
            'type' => Material::TYPE_YARN,
            'name' => 'テスト糸',
            'unit' => 'kg',
        ]);
        $greige = Greige::query()->create([
            'sku' => $greigeSku,
            'name' => 'テスト生機',
            'category' => '生地',
            'unit' => '反',
            'meters_per_tan' => 40,
        ]);
        $this->attachRecipe($greige, 0.2500, [
            ['material' => $yarn, 'qty_per_m' => 0.2000],
        ]);

        YarnStockMovementRecorder::recordAdjustment((int) $yarn->id, 6.000, '2026-12-01');
        $this->makeYarnRemainingKg($yarn, 8.000);

        $otherOrder = $this->makeGreigeOrder();
        YarnAllocation::query()->create([
            'purchase_order_id' => $otherOrder->id,
            'material_id' => $yarn->id,
            'qty_kg' => 2.000,
        ]);

        $order = $this->makeOrder(PurchaseOrderType::GREIGE, PurchaseOrderStatus::ORDERED, [
            ['qty_tan' => $qtyTan],
        ]);
        $line = $order->lines[0];
        $line->greige_id = $greige->id;
        $line->meters_per_tan = 40;
        $line->save();

        YarnAllocation::query()->create([
            'purchase_order_id' => $order->id,
            'material_id' => $yarn->id,
            'qty_kg' => $ownAllocationKg,
        ]);

        return $order->fresh(['lines.greige']);
    }

    /**
     * 指定糸の未入荷発注残を持つ糸発注を作る。
     *
     * @param  Material  $yarn  対象の糸
     * @param  float  $qtyKg  発注 kg。入荷済みは 0
     * @return PurchaseOrder  明細を読み込んだ糸発注
     */
    private function makeYarnRemainingKg(Material $yarn, float $qtyKg): PurchaseOrder
    {
        $order = $this->makeOrder(PurchaseOrderType::YARN, PurchaseOrderStatus::ORDERED, [
            ['qty_tan' => '0.00'],
        ]);
        $order->lines[0]->update([
            'material_id' => $yarn->id,
            'qty_kg' => $qtyKg,
            'received_qty_kg' => 0,
            'qty_tan' => 0,
            'meters_per_tan' => null,
            'greige_id' => null,
        ]);

        return $order->fresh(['lines.material']);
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
     * 発注一覧のうち、指定品番の材料不足マスの表示を返す。
     *
     * @param  string  $html  発注一覧の HTML
     * @param  string  $sku  行を見分ける品番
     * @return string  「不足」または「—」
     */
    private function indexShortageLabel(string $html, string $sku): string
    {
        $xpath = $this->htmlXPath($html);
        $row = $xpath->query('//tr[@data-sku="'.$sku.'"]')->item(0);
        $this->assertInstanceOf(DOMElement::class, $row, '品番 '.$sku.' の行がない');

        $cells = [];
        foreach ($row->childNodes as $child) {
            if ($child instanceof DOMElement && strtolower($child->tagName) === 'td') {
                $cells[] = $this->cellText($child);
            }
        }
        $this->assertCount(11, $cells, '発注一覧の列数');

        return $cells[9];
    }

    /**
     * 発注詳細の材料不足 KPI の表示を返す。
     *
     * @param  string  $html  発注詳細の HTML
     * @return string  「あり」または「なし」
     */
    private function showShortageKpi(string $html): string
    {
        $xpath = $this->htmlXPath($html);
        $node = $xpath->query(
            '//div[contains(concat(" ", normalize-space(@class), " "), " kpi ")]'
            .'[.//div[contains(concat(" ", normalize-space(@class), " "), " kpi__label ") and contains(normalize-space(.), "材料不足")]]'
            .'//span[contains(@class, "badge")]',
        )->item(0);
        $this->assertInstanceOf(DOMElement::class, $node, '材料不足の KPI が無い');

        return $this->cellText($node);
    }

    /**
     * HTML から XPath を返す。
     *
     * @param  string  $html  画面の HTML
     * @return DOMXPath  検索用
     */
    private function htmlXPath(string $html): DOMXPath
    {
        $dom = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="UTF-8">'.$html);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return new DOMXPath($dom);
    }

    /**
     * 要素内の表示文字列を、前後空白と連続空白を除いて返す。
     *
     * @param  DOMElement  $cell  対象の要素
     * @return string  比較用の文字列
     */
    private function cellText(DOMElement $cell): string
    {
        return trim(preg_replace('/\s+/u', ' ', $cell->textContent) ?? '');
    }
}
