<?php

namespace Tests\Mysql;

use App\Models\Purchase\GreigeProductionStart;
use App\Models\Purchase\GreigeProductionStartLine;
use App\Models\Yarn\YarnAllocation;
use App\Support\Yarn\YarnInventory;
use PHPUnit\Framework\Attributes\Group;
use Tests\Feature\Purchase\PreparesGreigeProductionStartOrders;
use Tests\TestCase;

/**
 * NF-01-05: 同じ印の開始は一度だけ反映する。
 *
 * 通常の php artisan test には含めない。S1-02-04 の DB 重複禁止そのものは代用しない。
 */
#[Group('mysql')]
class GreigeProductionStartDuplicateSubmitMysqlTest extends TestCase
{
    use UsesPortfolioVerifyMysql;
    use RunsConcurrentMysqlPosts;
    use PreparesGreigeProductionStartOrders;
    use PreparesNf01MysqlScenarios;

    /** 重ね合わせのやり直し上限 */
    private const MAX_OVERLAP_ATTEMPTS = 3;

    /** A の上部一文。再送では出さない */
    private const A_HEADER = '入力内容に不備があります。今回の登録は全件中止されました。';

    /** B の案内。再送では出さない */
    private const B_MESSAGE = '糸在庫が不足しています';

    /** D の上部一文。再送では出さない */
    private const D_HEADER = '登録できませんでした。内容は変わっていません。もう一度「生産開始登録」を押してください。';

    /** 成功時の案内 */
    private const SUCCESS_MESSAGE = '生産開始を登録しました。';

    /** 成功確定後の再送の案内 */
    private const ALREADY_MESSAGE = '生産開始は既に登録されています。';

    /**
     * NF-01-05 (a): 同じ印の連続送信を一度だけ反映する。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_overlapping_same_request_id_is_recorded_once(): void
    {
        $result = null;
        $prepared = null;

        for ($attempt = 1; $attempt <= self::MAX_OVERLAP_ATTEMPTS; $attempt++) {
            if ($attempt > 1) {
                $this->refreshVerifySchema();
            }
            $prepared = $this->makeOneLineNeeded5Kg();
            $order = $prepared['order'];
            $body = $this->selectedLineBody($order, '0.50', self::REQUEST_ID_P);

            $result = $this->runOverlappingPosts(
                [
                    'url' => $this->startStorePath($order),
                    'body' => $body,
                    'hold_after' => 'allocation',
                ],
                [
                    'url' => $this->startStorePath($order),
                    'body' => $body,
                ],
            );

            if ($result['saw_wait']) {
                break;
            }
        }

        $this->assertNotNull($result);
        $this->assertNotNull($prepared);
        $this->assertTrue(
            $result['saw_wait'],
            '先行の保存確定前に、後続が同じ印の判定・待機まで進んだことを確認できなかった'
        );

        $starts = GreigeProductionStart::query()->where('request_id', self::REQUEST_ID_P)->get();
        $this->assertCount(1, $starts);
        $this->assertSame((int) $prepared['order']->id, (int) $starts[0]->purchase_order_id);
        $lines = GreigeProductionStartLine::query()
            ->where('greige_production_start_id', $starts[0]->id)
            ->get();
        $this->assertCount(1, $lines);
        $this->assertSame('0.50', (string) $lines[0]->qty_tan);
        $this->assertEqualsWithDelta(
            5.000,
            YarnInventory::effectiveStockKg((int) $prepared['yarn']->id),
            0.0001
        );
        $allocation = YarnAllocation::query()
            ->where('purchase_order_id', $prepared['order']->id)
            ->firstOrFail();
        $this->assertEqualsWithDelta(5.000, (float) $allocation->qty_kg, 0.0001);
    }

    /**
     * NF-01-05 (b): 成功確定後の再送は新しい記録を作らない。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_resubmit_after_success_does_not_create_a_new_record(): void
    {
        $prepared = $this->makeOneLineNeeded5Kg();
        $order = $prepared['order'];
        $body = $this->selectedLineBody($order, '0.50', self::REQUEST_ID_P);

        $first = $this->from($this->startUrl($order))
            ->post($this->startStoreUrl($order), $body);
        $first->assertRedirect(route('purchases.show', $order->id));
        $first->assertSessionHas('success', self::SUCCESS_MESSAGE);

        $second = $this->from($this->startUrl($order))
            ->post($this->startStoreUrl($order), $body);
        $second->assertRedirect(route('purchases.show', $order->id));
        $second->assertSessionHas('success', self::ALREADY_MESSAGE);
        $second->assertSessionMissing('error');

        $detail = $this->get(route('purchases.show', $order->id));
        $detail->assertOk();
        $html = $detail->getContent();
        $this->assertStringContainsString(self::ALREADY_MESSAGE, $html);
        $this->assertStringNotContainsString(self::A_HEADER, $html);
        $this->assertStringNotContainsString(self::B_MESSAGE, $html);
        $this->assertStringNotContainsString(self::D_HEADER, $html);

        $starts = GreigeProductionStart::query()->where('purchase_order_id', $order->id)->get();
        $this->assertCount(1, $starts);
        $this->assertSame(self::REQUEST_ID_P, $starts[0]->request_id);
        $this->assertEqualsWithDelta(
            5.000,
            YarnInventory::effectiveStockKg((int) $prepared['yarn']->id),
            0.0001
        );
    }
}
