<?php

namespace Tests\Feature\Purchase;

use App\Models\Master\Material;
use App\Models\Purchase\GreigeProductionStart;
use App\Models\Purchase\GreigeProductionStartLine;
use App\Models\Purchase\PurchaseOrder;
use App\Models\Receiving\Receiving;
use App\Models\Receiving\ReceivingLine;
use App\Models\Yarn\YarnAllocation;
use App\Models\Yarn\YarnStockMovement;
use App\Support\Purchase\GreigeProductionProgress;
use App\Support\Purchase\PurchaseOrderStatus;
use App\Support\Purchase\PurchaseOrderType;
use App\Support\Qty\QtyHelper;
use App\Support\Yarn\YarnMovementType;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Receiving\AssertsGreigeReceivingSpec;
use Tests\TestCase;

/**
 * ST-01 / ST-02: 開始から入荷・進捗まで（または開始できないところまで）を1本で確認する。
 */
class GreigeProductionStartSystemTest extends TestCase
{
    use RefreshDatabase;
    use PreparesGreigeProductionStartOrders;
    use PreparesGreigeIntegrationTests;
    use AssertsGreigeReceivingSpec;

    /** 成功時の開始案内 */
    private const START_SUCCESS = '生産開始を登録しました。';

    /**
     * ST-01: 一部開始し、その分だけ入荷し、進捗が同時に違う。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_started_qty_can_be_received_and_progress_stays_split(): void
    {
        $prepared = $this->makeSystemOrder('PO-ST-001', 'G-ST-01', 'Y-ST-01', 100.000);
        $order = $prepared['order'];
        $line = $prepared['line'];
        $yarn = $prepared['yarn'];
        $sku = 'G-ST-01';

        $start = $this->startFromScreen($order, [
            ['id' => (int) $line->id, 'qty' => '4.00', 'selected' => true],
        ]);
        $start['response']->assertRedirect(route('purchases.show', $order->id));
        $start['response']->assertSessionHas('success', self::START_SUCCESS);

        $startRow = GreigeProductionStart::query()->where('purchase_order_id', $order->id)->firstOrFail();
        $startLine = GreigeProductionStartLine::query()
            ->where('greige_production_start_id', $startRow->id)
            ->firstOrFail();
        $consumption = YarnStockMovement::query()
            ->where('material_id', $yarn->id)
            ->where('movement_type', YarnMovementType::CONSUMPTION)
            ->firstOrFail();
        $allocation = YarnAllocation::query()
            ->where('purchase_order_id', $order->id)
            ->where('material_id', $yarn->id)
            ->firstOrFail();
        $this->assertSame('4.00', (string) $startLine->qty_tan);
        $this->assertEqualsWithDelta(-40.000, (float) $consumption->qty_kg, 0.0001);
        $this->assertEqualsWithDelta(60.000, (float) $allocation->qty_kg, 0.0001);

        $createUrl = route('receivings.create', ['type' => PurchaseOrderType::GREIGE]);
        $this->get($createUrl)->assertOk();
        $this->post(route('receivings.store'), $this->greigeStoreBody($order, $line, 4.00))
            ->assertRedirect(route('receivings.index'));

        $this->assertSame(1, Receiving::query()->count());
        $this->assertSame(1, ReceivingLine::query()->where('qty_tan', '4.00')->count());
        $this->assertSame((int) $startRow->id, (int) GreigeProductionStart::query()
            ->where('purchase_order_id', $order->id)
            ->value('id'));
        $this->assertSame(1, GreigeProductionStart::query()->where('purchase_order_id', $order->id)->count());
        $this->assertSame((int) $startLine->id, (int) $startLine->fresh()->id);
        $this->assertSame('4.00', (string) $startLine->fresh()->qty_tan);
        $this->assertSame((int) $consumption->id, (int) $consumption->fresh()->id);
        $this->assertEqualsWithDelta(-40.000, (float) $consumption->fresh()->qty_kg, 0.0001);
        $this->assertSame((int) $allocation->id, (int) $allocation->fresh()->id);
        $this->assertEqualsWithDelta(60.000, (float) $allocation->fresh()->qty_kg, 0.0001);

        $showHtml = $this->get(route('purchases.show', $order->id))->assertOk()->getContent();
        $this->assertStatusRow($showHtml, $sku, [
            '発注数量' => '10.00',
            '未生産' => '6.00',
            '生産中' => '0',
            '入荷済み' => '4.00',
            '生産進捗' => GreigeProductionProgress::PRODUCTION_PARTIAL,
            '入荷進捗' => GreigeProductionProgress::RECEIVING_PARTIAL,
        ]);
        $this->assertProgressCell(
            $this->get(route('purchases.index', ['code' => 'PO-ST-001']))->assertOk()->getContent(),
            $sku,
            GreigeProductionProgress::PRODUCTION_PARTIAL,
            GreigeProductionProgress::RECEIVING_PARTIAL,
        );
    }

    /**
     * ST-02: 倉庫に糸が無ければ開始できず、生機は入荷できない。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_missing_stock_blocks_start_and_receiving(): void
    {
        $prepared = $this->makeSystemOrder('PO-ST-002', 'G-ST-02', 'Y-ST-02', 0.0);
        $order = $prepared['order'];
        $line = $prepared['line'];
        $yarn = $prepared['yarn'];
        $beforeStarts = GreigeProductionStart::query()->count();
        $beforeStartLines = GreigeProductionStartLine::query()->count();
        $beforeMovements = YarnStockMovement::query()->count();
        $beforeReceivings = Receiving::query()->count();
        $allocationId = (int) YarnAllocation::query()
            ->where('purchase_order_id', $order->id)
            ->where('material_id', $yarn->id)
            ->value('id');

        $start = $this->startFromScreen($order, [
            ['id' => (int) $line->id, 'qty' => '4.00', 'selected' => true],
        ]);
        $start['response']->assertOk();
        $start['response']->assertSessionMissing('success');
        $html = $start['response']->getContent();
        $this->assertStringNotContainsString(self::A_HEADER, $html);
        $this->assertStringNotContainsString(self::D_HEADER, $html);
        $this->assertSame($beforeStarts, GreigeProductionStart::query()->count());
        $this->assertSame($beforeStartLines, GreigeProductionStartLine::query()->count());
        $this->assertSame($beforeMovements, YarnStockMovement::query()->count());
        $this->assertEqualsWithDelta(100.000, (float) YarnAllocation::query()->findOrFail($allocationId)->qty_kg, 0.0001);

        $createUrl = route('receivings.create', ['type' => PurchaseOrderType::GREIGE]);
        $createHtml = $this->get($createUrl)->assertOk()->getContent();
        $this->assertStringNotContainsString($order->code, $createHtml);

        $receive = $this->from($createUrl)
            ->post(route('receivings.store'), $this->greigeStoreBody($order, $line, 1.00));
        $receive->assertSessionMissing('success');
        $this->assertSame($beforeReceivings, Receiving::query()->count());
        $this->assertSame(0, ReceivingLine::query()->count());

        $sku = 'G-ST-02';
        $showHtml = $this->get(route('purchases.show', $order->id))->assertOk()->getContent();
        $this->assertStatusRow($showHtml, $sku, [
            '発注数量' => '10.00',
            '未生産' => '10.00',
            '生産中' => '0',
            '入荷済み' => '0',
            '生産進捗' => GreigeProductionProgress::PRODUCTION_ORDERED,
            '入荷進捗' => GreigeProductionProgress::RECEIVING_NONE,
        ]);
        $this->assertProgressCell(
            $this->get(route('purchases.index', ['code' => 'PO-ST-002']))->assertOk()->getContent(),
            $sku,
            GreigeProductionProgress::PRODUCTION_ORDERED,
            GreigeProductionProgress::RECEIVING_NONE,
        );
    }

    /**
     * システムの1明細発注を作り、レシピ・在庫・引当を付ける。
     *
     * @param  string  $code  発注番号
     * @param  string  $greigeSku  生機品番
     * @param  string  $yarnSku  糸品番
     * @param  float  $stockKg  実在庫 kg。0 なら増減行は作らない
     * @return array{order: PurchaseOrder, line: \App\Models\Purchase\PurchaseOrderLine, yarn: Material}
     */
    private function makeSystemOrder(string $code, string $greigeSku, string $yarnSku, float $stockKg): array
    {
        $order = $this->makeOrder(PurchaseOrderType::GREIGE, PurchaseOrderStatus::ORDERED, [
            ['qty_tan' => '10.00'],
        ]);
        $order->update(['code' => $code]);
        $this->setLineMetersTo40($order);
        $line = $order->lines[0];
        $line->greige?->update(['sku' => $greigeSku]);
        $order = $order->fresh(['lines.greige']);
        $line = $order->lines[0];
        $yarn = $this->attachSpecRecipeStockAndAllocation($order, $line, $stockKg, 100.000, $yarnSku);

        return [
            'order' => $order,
            'line' => $line,
            'yarn' => $yarn,
        ];
    }

    /**
     * 生産状況の指定品番行が、列見出しどおりの数量・進捗になっていることを確認する。
     *
     * @param  string  $html  発注詳細の HTML
     * @param  string  $sku  行を見分ける品番
     * @param  array<string, string>  $expected  列見出し => 反数または進捗名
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
     * @param  string  $production  生産進捗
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
        $this->assertSame([$production, $receiving], $badges, $sku.' の工程マス');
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
