<?php

namespace Tests\Feature\Inventory;

use App\Models\Master\Greige;
use App\Models\Master\Material;
use App\Models\Purchase\PurchaseOrder;
use App\Models\Recipe\GreigeRecipe;
use App\Models\Recipe\GreigeRecipeLine;
use App\Models\Yarn\YarnAllocation;
use App\Models\Yarn\YarnStockMovement;
use App\Support\Yarn\YarnMovementReference;
use App\Support\Yarn\YarnMovementType;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Purchase\PreparesGreigeProductionStartOrders;
use Tests\TestCase;

/**
 * 生産開始のあと、在庫一覧の糸タブ履歴に入荷行が残り消費が減少として出ることを確認する。
 *
 * R-02-01。開始の書き込み内容そのものは見ない。履歴欄の表示だけを、行の位置ではなく内容で照合する。
 */
class YarnMovementHistoryAfterProductionStartTest extends TestCase
{
    use RefreshDatabase;
    use PreparesGreigeProductionStartOrders;

    /** 仕様の糸品番 */
    private const YARN_SKU = 'Y-R02-01';

    /** 入荷日（Y-m-d） */
    private const RECEIVING_DATE = '2026-12-01';

    /** 入荷の備考 */
    private const RECEIVING_NOTE = 'テスト入荷150';

    /** 入荷数量の画面表示 */
    private const RECEIVING_QTY_LABEL = '+150.00 kg';

    /** 消費日（登録日を固定した日付） */
    private const CONSUMPTION_DATE = '2026-12-16';

    /** 消費数量の画面表示 */
    private const CONSUMPTION_QTY_LABEL = '-10.00 kg';

    /** 符号を重ねた禁止形 */
    private const FORBIDDEN_QTY_LABEL = '+-10.00 kg';

    /**
     * R-02-01: 既存の入荷行を残し、新しい消費行は減少として表示する。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_keeps_receiving_row_and_shows_consumption_as_decrease(): void
    {
        $this->freezeRegistrationTime();
        $order = $this->makeReceiving150Start10KgOrder();

        $before = $this->get(route('inventory.index', ['tab' => 'yarn']));
        $before->assertOk();
        $beforeTable = $this->historyTable($before);
        $this->assertHistoryColumns($beforeTable);
        $this->assertSame(1, $this->countMatchingHistoryRows(
            $beforeTable,
            self::RECEIVING_DATE,
            self::YARN_SKU,
            self::RECEIVING_QTY_LABEL,
            self::RECEIVING_NOTE,
        ));
        $this->assertSame(0, $this->countMatchingHistoryRows(
            $beforeTable,
            self::CONSUMPTION_DATE,
            self::YARN_SKU,
            self::CONSUMPTION_QTY_LABEL,
            '',
        ));
        $this->assertStringNotContainsString(self::FORBIDDEN_QTY_LABEL, (string) $before->getContent());

        $store = $this->post($this->startStoreUrl($order), $this->selectedLineBody($order, '1.00'));
        $store->assertRedirect(route('purchases.show', $order->id));

        $after = $this->get(route('inventory.index', ['tab' => 'yarn']));
        $after->assertOk();
        $after->assertSee('糸の入出庫履歴', false);
        $afterTable = $this->historyTable($after);
        $this->assertHistoryColumns($afterTable);
        $this->assertSame(1, $this->countMatchingHistoryRows(
            $afterTable,
            self::RECEIVING_DATE,
            self::YARN_SKU,
            self::RECEIVING_QTY_LABEL,
            self::RECEIVING_NOTE,
        ));
        $this->assertSame(1, $this->countMatchingHistoryRows(
            $afterTable,
            self::CONSUMPTION_DATE,
            self::YARN_SKU,
            self::CONSUMPTION_QTY_LABEL,
            '',
        ));
        $this->assertStringNotContainsString(self::FORBIDDEN_QTY_LABEL, (string) $after->getContent());
    }

    /**
     * 仕様の「入荷150kg・開始10kg」を返す。シーダーの入荷は使わない。
     *
     * レシピは⑤の1明細と同じ（長さ 40、qty_per_m 0.2000、ロス 0.2500）。
     * 今回開始 1.00 反の必要量は 10.000 kg。実在庫は入荷 150.000 kg だけ。
     *
     * @return PurchaseOrder  明細と生機マスタを読み込んだ発注
     */
    private function makeReceiving150Start10KgOrder(): PurchaseOrder
    {
        $order = $this->makeGreigeOrder();
        $line = $order->lines[0];
        $line->meters_per_tan = 40;
        $line->save();
        $line->greige->meters_per_tan = 100;
        $line->greige->save();

        $yarn = Material::query()->create([
            'sku' => self::YARN_SKU,
            'type' => Material::TYPE_YARN,
            'name' => 'テスト糸',
            'unit' => 'kg',
        ]);
        $this->attachRecipe($line->greige, 0.2500, [
            ['material' => $yarn, 'qty_per_m' => 0.2000],
        ]);

        YarnStockMovement::query()->create([
            'material_id' => $yarn->id,
            'movement_type' => YarnMovementType::RECEIVING,
            'qty_kg' => 150.000,
            'reference_type' => YarnMovementReference::RECEIVING_LINE,
            'reference_id' => 101,
            'movement_date' => self::RECEIVING_DATE,
            'note' => self::RECEIVING_NOTE,
        ]);
        YarnAllocation::query()->create([
            'purchase_order_id' => $order->id,
            'material_id' => $yarn->id,
            'qty_kg' => 10.000,
        ]);

        return $order->fresh(['lines.greige']);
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
     * 開始登録の POST 本文（選んだ1明細）を返す。表示用の数量は付けない。
     *
     * @param  PurchaseOrder  $order  明細が1件以上ある発注
     * @param  string  $qty  今回開始
     * @return array<string, mixed> POST する配列
     */
    private function selectedLineBody(PurchaseOrder $order, string $qty): array
    {
        return [
            'request_id' => self::REQUEST_ID_P,
            'lines' => [
                0 => [
                    'purchase_order_line_id' => (int) $order->lines->first()->id,
                    'qty_tan' => $qty,
                    'selected' => '1',
                ],
            ],
        ];
    }

    /**
     * ⑤と同じ登録時刻にする。消費日は BusinessDate::today() が見る日付。
     *
     * @return void 以降の now と登録日を固定する
     */
    private function freezeRegistrationTime(): void
    {
        config()->set('business.fixed_date', '2026-12-16');
        $this->travelTo('2026-12-16 14:00:00');
    }

    /**
     * 糸タブの「糸の入出庫履歴」見出しの下にある表を返す。
     *
     * 在庫一覧の表とは混ぜない。見出しが無いときは失敗にする。
     *
     * @param  TestResponse  $response  糸タブの GET 応答
     * @return DOMElement  履歴の table
     */
    private function historyTable(TestResponse $response): DOMElement
    {
        $dom = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="UTF-8">'.(string) $response->getContent());
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $xpath = new DOMXPath($dom);
        $nodes = $xpath->query(
            '//h2[contains(normalize-space(.), "糸の入出庫履歴")]/ancestor::div[contains(concat(" ", normalize-space(@class), " "), " card ")][1]//table',
        );
        $this->assertNotFalse($nodes);
        $this->assertSame(1, $nodes->length, '履歴見出しの下に表が1つあること');
        $table = $nodes->item(0);
        $this->assertInstanceOf(DOMElement::class, $table);

        return $table;
    }

    /**
     * 履歴表の列が見出しどおり4つであることを確認する。
     *
     * @param  DOMElement  $table  糸の入出庫履歴の表
     * @return void 列数が違うときは失敗にする
     */
    private function assertHistoryColumns(DOMElement $table): void
    {
        $headers = [];
        foreach ($table->getElementsByTagName('th') as $th) {
            $headers[] = $this->cellText($th);
        }
        $this->assertSame(['日付', '糸品番', '数量', '備考'], $headers);
    }

    /**
     * 履歴表のうち、日付・糸品番・数量・備考がすべて一致する行の件数を返す。
     *
     * 行の位置では特定しない。セル文字列は前後空白を除いて比べる。
     *
     * @param  DOMElement  $table  糸の入出庫履歴の表
     * @param  string  $date  日付（Y-m-d）
     * @param  string  $sku  糸品番
     * @param  string  $qtyLabel  画面の数量（例: +150.00 kg）
     * @param  string  $note  備考。空なら空文字
     * @return int  一致した行数
     */
    private function countMatchingHistoryRows(
        DOMElement $table,
        string $date,
        string $sku,
        string $qtyLabel,
        string $note,
    ): int {
        $matched = 0;
        $body = $table->getElementsByTagName('tbody')->item(0);
        $this->assertInstanceOf(DOMElement::class, $body);

        foreach ($body->getElementsByTagName('tr') as $row) {
            $cells = [];
            foreach ($row->childNodes as $child) {
                if ($child instanceof DOMElement && strtolower($child->tagName) === 'td') {
                    $cells[] = $this->cellText($child);
                }
            }
            if (count($cells) !== 4) {
                continue;
            }
            if (
                $cells[0] === $date
                && $cells[1] === $sku
                && $cells[2] === $qtyLabel
                && $cells[3] === $note
            ) {
                $matched++;
            }
        }

        return $matched;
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
