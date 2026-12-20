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
 * NF-01-03: 同時開始でも糸の実在庫を超えて消費しない。
 *
 * 通常の php artisan test には含めない。S2-04-06 は先行完了後の判定なので代用しない。
 */
#[Group('mysql')]
class GreigeProductionStartConcurrentMysqlTest extends TestCase
{
    use UsesPortfolioVerifyMysql;
    use RunsConcurrentMysqlPosts;
    use PreparesGreigeProductionStartOrders;
    use PreparesNf01MysqlScenarios;

    /** 重ね合わせのやり直し上限 */
    private const MAX_OVERLAP_ATTEMPTS = 3;

    /** A の上部一文。同時開始の失敗では出さない */
    private const A_HEADER = '入力内容に不備があります。今回の登録は全件中止されました。';

    /** B の上部一文 */
    private const B_HEADER = '糸在庫が不足しています。今回の登録は全件中止されました。開始数量を修正して再登録してください。';

    /** D の上部一文。同時開始の失敗では出さない */
    private const D_HEADER = '登録できませんでした。内容は変わっていません。もう一度「生産開始登録」を押してください。';

    /** 成功時の案内 */
    private const SUCCESS_MESSAGE = '生産開始を登録しました。';

    /**
     * NF-01-03: 同時開始でも糸の実在庫を超えて消費しない。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_concurrent_starts_do_not_consume_more_than_stock(): void
    {
        $result = null;
        $pair = null;
        $allocationA = null;
        $allocationB = null;

        for ($attempt = 1; $attempt <= self::MAX_OVERLAP_ATTEMPTS; $attempt++) {
            if ($attempt > 1) {
                $this->refreshVerifySchema();
            }
            $pair = $this->makeConcurrentStartPair();
            $allocationA = YarnAllocation::query()
                ->where('purchase_order_id', $pair['order_a']->id)
                ->firstOrFail();
            $allocationB = YarnAllocation::query()
                ->where('purchase_order_id', $pair['order_b']->id)
                ->firstOrFail();

            $result = $this->runOverlappingPosts(
                [
                    'url' => $this->startStorePath($pair['order_a']),
                    'body' => $this->selectedLineBody($pair['order_a'], '0.50', self::REQUEST_ID_P),
                    'hold_after' => 'allocation',
                ],
                [
                    'url' => $this->startStorePath($pair['order_b']),
                    'body' => $this->selectedLineBody($pair['order_b'], '0.50', self::REQUEST_ID_Q),
                ],
            );

            if ($result['saw_wait']) {
                break;
            }
        }

        $this->assertNotNull($result);
        $this->assertNotNull($pair);
        $this->assertTrue(
            $result['saw_wait'],
            '先行の保存確定前に、後続が同じ糸の判定・待機まで進んだことを確認できなかった'
        );

        $responses = [$result['first'], $result['second']];
        $successes = array_values(array_filter($responses, fn (array $row): bool => $this->isStartSuccess($row)));
        $failures = array_values(array_filter($responses, fn (array $row): bool => ! $this->isStartSuccess($row)));

        $this->assertCount(1, $successes, '片方だけ成功すること');
        $this->assertCount(1, $failures, 'もう片方は更新後の在庫で止まること');
        $this->assertSame(self::SUCCESS_MESSAGE, (string) $successes[0]['success']);
        $this->assertStringContainsString(self::B_HEADER, (string) $failures[0]['content']);
        $this->assertStringNotContainsString(self::A_HEADER, (string) $failures[0]['content']);
        $this->assertStringNotContainsString(self::D_HEADER, (string) $failures[0]['content']);
        $this->assertStringNotContainsString(self::A_HEADER, (string) $successes[0]['content']);
        $this->assertStringNotContainsString(self::B_HEADER, (string) $successes[0]['content']);
        $this->assertStringNotContainsString(self::D_HEADER, (string) $successes[0]['content']);

        $starts = GreigeProductionStart::query()->orderBy('id')->get();
        $this->assertCount(1, $starts);
        $this->assertContains($starts[0]->request_id, [self::REQUEST_ID_P, self::REQUEST_ID_Q]);
        $lines = GreigeProductionStartLine::query()->where('greige_production_start_id', $starts[0]->id)->get();
        $this->assertCount(1, $lines);
        $this->assertSame('0.50', (string) $lines[0]->qty_tan);

        $this->assertEqualsWithDelta(2.000, YarnInventory::effectiveStockKg((int) $pair['yarn']->id), 0.0001);

        $freshA = YarnAllocation::query()->find($allocationA->id);
        $freshB = YarnAllocation::query()->find($allocationB->id);
        $this->assertNotNull($freshA);
        $this->assertNotNull($freshB);
        $qtyA = (float) $freshA->qty_kg;
        $qtyB = (float) $freshB->qty_kg;
        $this->assertEqualsWithDelta(15.000, $qtyA + $qtyB, 0.0001);
        $this->assertTrue(
            (abs($qtyA - 5.000) < 0.0001 && abs($qtyB - 10.000) < 0.0001)
            || (abs($qtyB - 5.000) < 0.0001 && abs($qtyA - 10.000) < 0.0001)
        );
        if (abs($qtyA - 10.000) < 0.0001) {
            $this->assertSame((int) $allocationA->id, (int) $freshA->id);
        }
        if (abs($qtyB - 10.000) < 0.0001) {
            $this->assertSame((int) $allocationB->id, (int) $freshB->id);
        }
    }

    /**
     * 開始の成功（発注詳細へ戻る）かを返す。
     *
     * @param  array<string, mixed>  $response  ワーカーの応答
     * @return bool  成功なら true
     */
    private function isStartSuccess(array $response): bool
    {
        $location = (string) ($response['location'] ?? '');
        $success = (string) ($response['success'] ?? '');

        return str_contains($location, '/purchases/')
            && $success === self::SUCCESS_MESSAGE;
    }
}
