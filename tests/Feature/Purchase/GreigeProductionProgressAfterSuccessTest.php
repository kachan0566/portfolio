<?php

namespace Tests\Feature\Purchase;

use App\Models\Master\Greige;
use App\Models\Master\Material;
use App\Models\Purchase\PurchaseOrder;
use App\Models\Recipe\GreigeRecipe;
use App\Models\Recipe\GreigeRecipeLine;
use App\Models\Yarn\YarnAllocation;
use App\Services\Yarn\YarnStockMovementRecorder;
use App\Support\Purchase\GreigeProductionProgress;
use App\Support\Purchase\PurchaseOrderStatus;
use App\Support\Purchase\PurchaseOrderType;
use App\Support\Qty\QtyHelper;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Receiving\AssertsGreigeReceivingSpec;
use Tests\TestCase;

/**
 * 開始・入荷が成功したあと、詳細と一覧が同じ決まりの数量・進捗になることを確認する。
 *
 * 登録の可否そのものはスライス2・3。ここでは成功後の見え方だけ見る。
 */
class GreigeProductionProgressAfterSuccessTest extends TestCase
{
    use RefreshDatabase;
    use PreparesGreigeProductionStartOrders;
    use AssertsGreigeReceivingSpec;

    /**
     * S4-02-05: 開始に成功すると生産側だけが更新される。入荷済みは変わらない。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_start_success_updates_production_side_only(): void
    {
        $order = $this->makeStartUpdateOrder();
        $sku = (string) $order->lines[0]->greige?->sku;

        $beforeShow = $this->get(route('purchases.show', $order->id))->assertOk()->getContent();
        $this->assertStatusRow($beforeShow, $sku, [
            '発注数量' => '10.00',
            '未生産' => '6.00',
            '生産中' => '2.00',
            '入荷済み' => '2.00',
            '生産進捗' => GreigeProductionProgress::PRODUCTION_PARTIAL,
            '入荷進捗' => GreigeProductionProgress::RECEIVING_PARTIAL,
        ]);
        $this->assertProgressCell(
            $this->get(route('purchases.index'))->assertOk()->getContent(),
            $sku,
            GreigeProductionProgress::PRODUCTION_PARTIAL,
            GreigeProductionProgress::RECEIVING_PARTIAL,
        );

        $this->post($this->startStoreUrl($order), $this->selectedLineBody($order, '6.00', self::REQUEST_ID_Q))
            ->assertRedirect(route('purchases.show', $order->id));

        $afterShow = $this->get(route('purchases.show', $order->id))->assertOk()->getContent();
        $this->assertStatusRow($afterShow, $sku, [
            '発注数量' => '10.00',
            '未生産' => '0.00',
            '生産中' => '8.00',
            '入荷済み' => '2.00',
            '生産進捗' => GreigeProductionProgress::PRODUCTION_IN_PROGRESS,
            '入荷進捗' => GreigeProductionProgress::RECEIVING_PARTIAL,
        ]);
        $this->assertStringContainsString(
            GreigeProductionProgress::PRODUCTION_IN_PROGRESS,
            $this->elementText($afterShow, 'greige-kpi-production-progress'),
        );
        $this->assertStringContainsString(
            GreigeProductionProgress::RECEIVING_PARTIAL,
            $this->elementText($afterShow, 'greige-kpi-receiving-progress'),
        );
        $this->assertProgressCell(
            $this->get(route('purchases.index'))->assertOk()->getContent(),
            $sku,
            GreigeProductionProgress::PRODUCTION_IN_PROGRESS,
            GreigeProductionProgress::RECEIVING_PARTIAL,
        );
    }

    /**
     * S4-02-06: 入荷に成功すると数量・進捗が更新され、全量入荷で生産進捗を出さなくなる。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_receiving_success_updates_qty_and_hides_production_when_fully_received(): void
    {
        $partial = $this->makePartialReceivingUpdateOrder();
        $partialSku = (string) $partial->lines[0]->greige?->sku;

        $this->post(route('receivings.store'), $this->greigeStoreBody($partial, $partial->lines[0], 2.00))
            ->assertRedirect(route('receivings.index'));

        $partialShow = $this->get(route('purchases.show', $partial->id))->assertOk()->getContent();
        $this->assertStatusRow($partialShow, $partialSku, [
            '発注数量' => '10.00',
            '未生産' => '4.00',
            '生産中' => '4.00',
            '入荷済み' => '2.00',
            '生産進捗' => GreigeProductionProgress::PRODUCTION_PARTIAL,
            '入荷進捗' => GreigeProductionProgress::RECEIVING_PARTIAL,
        ]);
        $this->assertProgressCell(
            $this->get(route('purchases.index'))->assertOk()->getContent(),
            $partialSku,
            GreigeProductionProgress::PRODUCTION_PARTIAL,
            GreigeProductionProgress::RECEIVING_PARTIAL,
        );

        $complete = $this->makeFullReceivingUpdateOrder();
        $completeSku = (string) $complete->lines[0]->greige?->sku;

        $this->post(route('receivings.store'), $this->greigeStoreBody($complete, $complete->lines[0], 6.00))
            ->assertRedirect(route('receivings.index'));

        $completeShow = $this->get(route('purchases.show', $complete->id))->assertOk()->getContent();
        $this->assertStatusRow($completeShow, $completeSku, [
            '発注数量' => '10.00',
            '未生産' => '0.00',
            '生産中' => '0.00',
            '入荷済み' => '10.00',
            '生産進捗' => '',
            '入荷進捗' => GreigeProductionProgress::RECEIVING_DONE,
        ]);
        $productionKpi = $this->elementText($completeShow, 'greige-kpi-production-progress');
        $this->assertStringContainsString('生産進捗', $productionKpi);
        $this->assertStringNotContainsString(GreigeProductionProgress::PRODUCTION_ORDERED, $productionKpi);
        $this->assertStringNotContainsString(GreigeProductionProgress::PRODUCTION_PARTIAL, $productionKpi);
        $this->assertStringNotContainsString(GreigeProductionProgress::PRODUCTION_IN_PROGRESS, $productionKpi);
        $this->assertStringContainsString(
            GreigeProductionProgress::RECEIVING_DONE,
            $this->elementText($completeShow, 'greige-kpi-receiving-progress'),
        );
        $this->assertProgressCell(
            $this->get(route('purchases.index'))->assertOk()->getContent(),
            $completeSku,
            '',
            GreigeProductionProgress::RECEIVING_DONE,
        );
    }

    /**
     * 仕様の「開始更新の1明細」を作る。長さ40、レシピは必要5kgと同じ。
     *
     * @return PurchaseOrder  明細1件。開始 4.00・入荷 2.00 済み
     */
    private function makeStartUpdateOrder(): PurchaseOrder
    {
        $order = $this->makeOrder(PurchaseOrderType::GREIGE, PurchaseOrderStatus::ORDERED, [
            ['qty_tan' => '10.00', 'received_qty_tan' => '2.00'],
        ]);
        $line = $order->lines[0];
        $line->meters_per_tan = 40;
        $line->save();
        $this->addStartQty($order, $line, '4.00', self::REQUEST_ID_P);
        $this->addReceivingQty($line, '2.00');

        $yarn = $this->createYarn();
        $this->attachRecipe($line->greige, 0.2500, [
            ['material' => $yarn, 'qty_per_m' => 0.2000],
        ]);
        YarnStockMovementRecorder::recordAdjustment((int) $yarn->id, 60.000, '2026-12-01');
        YarnAllocation::query()->create([
            'purchase_order_id' => $order->id,
            'material_id' => $yarn->id,
            'qty_kg' => 60.000,
        ]);

        return $order->fresh(['lines.greige']);
    }

    /**
     * 仕様の「一部入荷の更新」を作る。開始 6.00、入荷なし。
     *
     * @return PurchaseOrder  明細1件。長さ100
     */
    private function makePartialReceivingUpdateOrder(): PurchaseOrder
    {
        $order = $this->makeOrder(PurchaseOrderType::GREIGE, PurchaseOrderStatus::ORDERED, [
            ['qty_tan' => '10.00'],
        ]);
        $this->addStartQty($order, $order->lines[0], '6.00', self::REQUEST_ID_P);

        return $order->fresh(['lines.greige']);
    }

    /**
     * 仕様の「全量入荷の更新」を作る。開始 10.00、入荷 4.00。
     *
     * @return PurchaseOrder  明細1件。長さ100
     */
    private function makeFullReceivingUpdateOrder(): PurchaseOrder
    {
        $order = $this->makeOrder(PurchaseOrderType::GREIGE, PurchaseOrderStatus::ORDERED, [
            ['qty_tan' => '10.00', 'received_qty_tan' => '4.00'],
        ]);
        $this->addStartQty($order, $order->lines[0], '10.00', self::REQUEST_ID_Q);
        $this->addReceivingQty($order->lines[0], '4.00');

        return $order->fresh(['lines.greige']);
    }

    /**
     * 1明細を選んだ開始登録の送信本文を返す。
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
            'lines' => [[
                'purchase_order_line_id' => (int) $order->lines->first()->id,
                'qty_tan' => $qty,
                'selected' => '1',
            ]],
        ];
    }

    /**
     * テスト用の糸マスタを1件作る。
     *
     * @return Material  保存した糸
     */
    private function createYarn(): Material
    {
        return Material::query()->create([
            'sku' => 'Y-S4-'.bin2hex(random_bytes(3)),
            'type' => Material::TYPE_YARN,
            'name' => 'テスト糸',
            'unit' => 'kg',
        ]);
    }

    /**
     * 生機にレシピと糸の行を付ける。
     *
     * @param  Greige|null  $greige  明細の生機。無ければ何もしない
     * @param  float  $lossRate  ロス率
     * @param  list<array{material: Material, qty_per_m: float}>  $lines  糸と 1m あたり kg
     * @return void 行の追加だけ行う
     */
    private function attachRecipe(?Greige $greige, float $lossRate, array $lines): void
    {
        if ($greige === null) {
            return;
        }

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
    }

    /**
     * 生産状況の指定品番行が、列見出しどおりの数量・進捗になっていることを確認する。
     *
     * @param  string  $html  発注詳細の HTML
     * @param  string  $sku  行を見分ける品番
     * @param  array<string, string>  $expected  列見出し => 反数（小数2桁）または進捗名。空文字は生産進捗を出さない
     * @return void 合否は PHPUnit のアサーションで判定する
     */
    private function assertStatusRow(string $html, string $sku, array $expected): void
    {
        foreach ($expected as $header => $value) {
            $cell = $this->statusCell($html, $sku, $header);
            if (in_array($header, ['生産進捗', '入荷進捗'], true)) {
                $this->assertSame($value, $cell, $sku.' の '.$header);

                continue;
            }

            $this->assertSame(
                QtyHelper::formatTanCount((float) $value).'反',
                $cell,
                $sku.' の '.$header
            );
        }
    }

    /**
     * 生産状況表の、指定品番・列のセル文字列を返す。
     *
     * @param  string  $html  発注詳細の HTML
     * @param  string  $sku  行を見分ける品番
     * @param  string  $header  列見出し
     * @return string  セルの表示文字列
     */
    private function statusCell(string $html, string $sku, string $header): string
    {
        $xpath = $this->htmlXPath($html);
        $headers = $xpath->query('//table[@id="greige-production-status-table"]/thead//th');
        $this->assertNotFalse($headers);
        $index = 0;
        $found = null;
        foreach ($headers as $th) {
            if (trim($th->textContent) === $header) {
                $found = $index;
                break;
            }
            $index++;
        }
        $this->assertNotNull($found, $header.' の列がない');

        $row = $xpath->query('//table[@id="greige-production-status-table"]/tbody/tr[@data-sku="'.$sku.'"]')->item(0);
        $this->assertInstanceOf(DOMElement::class, $row, '品番 '.$sku.' の行がない');

        $cells = [];
        foreach ($row->childNodes as $child) {
            if ($child instanceof DOMElement && $child->tagName === 'td') {
                $cells[] = $child;
            }
        }
        $this->assertArrayHasKey($found, $cells);

        return trim($cells[$found]->textContent);
    }

    /**
     * 工程マスの進捗が、詳細と同じ言葉であることを確認する。
     *
     * @param  string  $html  発注一覧の HTML
     * @param  string  $sku  行を見分ける品番
     * @param  string  $production  生産進捗。出さないときは空文字
     * @param  string  $receiving  入荷進捗
     * @return void 合否は PHPUnit のアサーションで判定する
     */
    private function assertProgressCell(string $html, string $sku, string $production, string $receiving): void
    {
        $xpath = $this->htmlXPath($html);
        $cell = $xpath->query('//tr[@data-sku="'.$sku.'"]//*[contains(@class,"greige-index-progress")]')->item(0);
        $this->assertInstanceOf(DOMElement::class, $cell, '品番 '.$sku.' の進捗マスがない');

        $badges = [];
        foreach ($cell->getElementsByTagName('span') as $span) {
            $badges[] = trim($span->textContent);
        }
        $expected = $production === '' ? [$receiving] : [$production, $receiving];
        $this->assertSame($expected, $badges, $sku.' の工程マス');
    }

    /**
     * 指定 id の要素の表示文字列を返す。
     *
     * @param  string  $html  画面全体の HTML
     * @param  string  $id  要素の id
     * @return string  該当要素のテキスト。無ければこのメソッドで失敗する
     */
    private function elementText(string $html, string $id): string
    {
        $xpath = $this->htmlXPath($html);
        $node = $xpath->query('//*[@id="'.$id.'"]')->item(0);
        $this->assertInstanceOf(DOMElement::class, $node, $id.' がない');

        return trim($node->textContent);
    }

    /**
     * HTML から XPath を作る。
     *
     * @param  string  $html  画面全体の HTML
     * @return DOMXPath  検索用
     */
    private function htmlXPath(string $html): DOMXPath
    {
        $document = new DOMDocument();
        $loaded = $document->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NOERROR);
        $this->assertTrue($loaded);

        return new DOMXPath($document);
    }
}
