<?php

namespace Tests\Feature\Inventory;

use App\Models\Master\Greige;
use App\Models\Master\Material;
use App\Models\Purchase\PurchaseOrder;
use App\Models\Recipe\GreigeRecipe;
use App\Models\Recipe\GreigeRecipeLine;
use App\Models\Yarn\YarnAllocation;
use App\Services\Yarn\YarnStockMovementRecorder;
use App\Support\Purchase\PurchaseOrderType;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Purchase\PreparesGreigeProductionStartOrders;
use Tests\TestCase;

/**
 * 生産開始のあと、今回使っていない糸の在庫一覧表示が変わらないことを確認する。
 *
 * R-01-01。今回使った糸の消費量・引当の減少量は見ない。糸Bの現在庫・引当・利用可能だけを、品番で照合する。
 */
class YarnInventoryDisplayAfterProductionStartTest extends TestCase
{
    use RefreshDatabase;
    use PreparesGreigeProductionStartOrders;

    /** 今回使う糸の品番。表示値の合否には使わない */
    private const YARN_A_SKU = 'Y-R01-A';

    /** 今回使わない糸の品番 */
    private const YARN_B_SKU = 'Y-R01-B';

    /** 開始後も変わらない現在庫の画面表示 */
    private const STOCK_LABEL = '20.00 kg';

    /** 開始後も変わらない引当の画面表示 */
    private const ALLOCATED_LABEL = '3.00 kg';

    /** 開始後も変わらない利用可能の画面表示 */
    private const AVAILABLE_LABEL = '17.00 kg';

    /**
     * R-01-01: 今回使わない糸の在庫表示に影響しない。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_unused_yarn_inventory_display_unchanged_after_start(): void
    {
        $order = $this->makeUnusedYarnBStartOrder();

        $before = $this->get(route('inventory.index', ['tab' => 'yarn']));
        $before->assertOk();
        $beforeRow = $this->yarnInventoryRow($before, self::YARN_B_SKU);
        $this->assertYarnInventoryColumns($before);
        $this->assertSame(self::STOCK_LABEL, $beforeRow['stock']);
        $this->assertSame(self::ALLOCATED_LABEL, $beforeRow['allocated']);
        $this->assertSame(self::AVAILABLE_LABEL, $beforeRow['available']);

        $store = $this->post($this->startStoreUrl($order), $this->startOnlyLineABody($order));
        $store->assertRedirect(route('purchases.show', $order->id));

        $after = $this->get(route('inventory.index', ['tab' => 'yarn']));
        $after->assertOk();
        $afterRow = $this->yarnInventoryRow($after, self::YARN_B_SKU);
        $this->assertYarnInventoryColumns($after);
        $this->assertSame(self::STOCK_LABEL, $afterRow['stock']);
        $this->assertSame(self::ALLOCATED_LABEL, $afterRow['allocated']);
        $this->assertSame(self::AVAILABLE_LABEL, $afterRow['available']);
        $this->assertSame($beforeRow, $afterRow);
    }

    /**
     * 仕様の「未使用糸Bの開始」を返す。シーダーの入荷は使わない。
     *
     * 明細Aだけ開始する。糸Bには現在庫 20kg とゼロではない引当 3kg を残す。
     *
     * @return PurchaseOrder  明細と生機マスタを読み込んだ発注
     */
    private function makeUnusedYarnBStartOrder(): PurchaseOrder
    {
        $order = $this->makeOrder(PurchaseOrderType::GREIGE, 'ordered', [
            ['qty_tan' => '10.00'],
            ['qty_tan' => '8.00'],
        ]);
        $lineA = $order->lines[0];
        $lineB = $order->lines[1];
        $lineA->meters_per_tan = 40;
        $lineA->save();

        $yarnA = $this->createYarn(self::YARN_A_SKU);
        $yarnB = $this->createYarn(self::YARN_B_SKU);
        $this->attachRecipe($lineA->greige, 0.2500, [
            ['material' => $yarnA, 'qty_per_m' => 0.2000],
        ]);
        $this->attachRecipe($lineB->greige, 0.2500, [
            ['material' => $yarnB, 'qty_per_m' => 0.2000],
        ]);

        YarnStockMovementRecorder::recordAdjustment((int) $yarnA->id, 10.000, '2026-12-01');
        YarnStockMovementRecorder::recordAdjustment((int) $yarnB->id, 20.000, '2026-12-01');
        YarnAllocation::query()->create([
            'purchase_order_id' => $order->id,
            'material_id' => $yarnA->id,
            'qty_kg' => 10.000,
        ]);
        YarnAllocation::query()->create([
            'purchase_order_id' => $order->id,
            'material_id' => $yarnB->id,
            'qty_kg' => 3.000,
        ]);

        return $order->fresh(['lines.greige']);
    }

    /**
     * 明細Aだけを選び、Bは数量を残してチェックを外した POST 本文を返す。
     *
     * @param  PurchaseOrder  $order  明細が2件ある発注
     * @return array<string, mixed> POST する配列
     */
    private function startOnlyLineABody(PurchaseOrder $order): array
    {
        return [
            'request_id' => self::REQUEST_ID_P,
            'lines' => [
                0 => [
                    'purchase_order_line_id' => (int) $order->lines[0]->id,
                    'qty_tan' => '0.50',
                    'selected' => '1',
                ],
                1 => [
                    'purchase_order_line_id' => (int) $order->lines[1]->id,
                    'qty_tan' => '8.00',
                ],
            ],
        ];
    }

    /**
     * 指定品番の糸マスタを1件作る。
     *
     * @param  string  $sku  糸品番
     * @return Material  保存した糸
     */
    private function createYarn(string $sku): Material
    {
        return Material::query()->create([
            'sku' => $sku,
            'type' => Material::TYPE_YARN,
            'name' => 'テスト糸',
            'unit' => 'kg',
        ]);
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
     * 糸在庫一覧の表を返す。履歴の表とは混ぜない。
     *
     * @param  TestResponse  $response  糸タブの GET 応答
     * @return DOMElement  糸在庫一覧の table
     */
    private function yarnInventoryTable(TestResponse $response): DOMElement
    {
        $xpath = $this->htmlXPath((string) $response->getContent());
        $nodes = $xpath->query(
            '//h2[contains(normalize-space(.), "糸在庫一覧")]/ancestor::div[contains(concat(" ", normalize-space(@class), " "), " card ")][1]//table',
        );
        $this->assertNotFalse($nodes);
        $this->assertSame(1, $nodes->length, '糸在庫一覧の見出しの下に表が1つあること');
        $table = $nodes->item(0);
        $this->assertInstanceOf(DOMElement::class, $table);

        return $table;
    }

    /**
     * 糸在庫一覧の列が見出しどおりであることを確認する。
     *
     * @param  TestResponse  $response  糸タブの GET 応答
     * @return void 列が違うときは失敗にする
     */
    private function assertYarnInventoryColumns(TestResponse $response): void
    {
        $table = $this->yarnInventoryTable($response);
        $headers = [];
        foreach ($table->getElementsByTagName('th') as $th) {
            $headers[] = $this->cellText($th);
        }
        $this->assertSame(['糸品番', '現在庫', '発注残', '引当', '利用可能'], $headers);
    }

    /**
     * 糸在庫一覧のうち、指定品番の現在庫・引当・利用可能を返す。
     *
     * 行の位置では特定しない。発注残は合否に使わない。
     *
     * @param  TestResponse  $response  糸タブの GET 応答
     * @param  string  $sku  糸品番
     * @return array{stock: string, allocated: string, available: string}  画面の数量
     */
    private function yarnInventoryRow(TestResponse $response, string $sku): array
    {
        $table = $this->yarnInventoryTable($response);
        $body = $table->getElementsByTagName('tbody')->item(0);
        $this->assertInstanceOf(DOMElement::class, $body);

        foreach ($body->getElementsByTagName('tr') as $row) {
            $cells = [];
            foreach ($row->childNodes as $child) {
                if ($child instanceof DOMElement && strtolower($child->tagName) === 'td') {
                    $cells[] = $this->cellText($child);
                }
            }
            if (count($cells) !== 5) {
                continue;
            }
            if (! str_contains($cells[0], $sku)) {
                continue;
            }

            return [
                'stock' => $cells[1],
                'allocated' => $cells[3],
                'available' => $cells[4],
            ];
        }

        $this->fail('糸品番 '.$sku.' の行が糸在庫一覧にない');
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
     * セル内の表示文字列を、前後空白と連続空白を除いて返す。
     *
     * @param  DOMElement  $cell  th または td
     * @return string  比較用の文字列
     */
    private function cellText(DOMElement $cell): string
    {
        return trim(preg_replace('/\s+/u', ' ', $cell->textContent) ?? '');
    }
}
