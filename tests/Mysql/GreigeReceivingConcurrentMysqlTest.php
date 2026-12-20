<?php

namespace Tests\Mysql;

use App\Models\Purchase\GreigeProductionStartLine;
use App\Models\Receiving\Receiving;
use App\Models\Receiving\ReceivingLine;
use App\Support\Purchase\GreigeProductionProgress;
use PHPUnit\Framework\Attributes\Group;
use Tests\Feature\Purchase\PreparesGreigeProductionStartOrders;
use Tests\Feature\Receiving\AssertsGreigeReceivingSpec;
use Tests\TestCase;

/**
 * NF-01-04: 同時入荷でも累計入荷が累計開始を超えない。
 *
 * 通常の php artisan test には含めない。S3-02-05 は先行完了後の判定なので代用しない。
 */
#[Group('mysql')]
class GreigeReceivingConcurrentMysqlTest extends TestCase
{
    use UsesPortfolioVerifyMysql;
    use RunsConcurrentMysqlPosts;
    use PreparesGreigeProductionStartOrders;
    use AssertsGreigeReceivingSpec;

    /** 重ね合わせのやり直し上限 */
    private const MAX_OVERLAP_ATTEMPTS = 3;

    /**
     * NF-01-04: 同時入荷でも累計入荷が累計開始を超えない。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_concurrent_receivings_do_not_exceed_started_qty(): void
    {
        $result = null;
        $order = null;
        $before = null;

        for ($attempt = 1; $attempt <= self::MAX_OVERLAP_ATTEMPTS; $attempt++) {
            if ($attempt > 1) {
                $this->refreshVerifySchema();
            }

            $order = $this->makeGreigeOrder();
            $order->update(['code' => 'PO-N4']);
            $order->lines[0]->greige->update(['sku' => 'G-N4']);
            $order = $order->fresh(['lines.greige']);
            $line = $order->lines[0];
            $this->addStartQty($order, $line, '4.00', self::REQUEST_ID_P);
            $before = $this->receivingDataSnapshot();
            $body = $this->greigeStoreBody($order, $line, 3.00);

            $result = $this->runOverlappingPosts(
                [
                    'url' => '/receivings',
                    'body' => $body,
                    'hold_after' => 'receiving_line',
                ],
                [
                    'url' => '/receivings',
                    'body' => $body,
                ],
            );

            if ($result['saw_wait']) {
                break;
            }
        }

        $this->assertNotNull($result);
        $this->assertNotNull($order);
        $this->assertNotNull($before);
        $this->assertTrue(
            $result['saw_wait'],
            '先行の保存確定前に、後続が同じ発注の判定・待機まで進んだことを確認できなかった'
        );

        $responses = [$result['first'], $result['second']];
        $successes = array_values(array_filter($responses, fn (array $row): bool => $this->isReceivingSuccess($row)));
        $failures = array_values(array_filter($responses, fn (array $row): bool => ! $this->isReceivingSuccess($row)));

        $this->assertCount(1, $successes, '片方だけ成功すること');
        $this->assertCount(1, $failures, 'もう片方は上限超過で止まること');
        $this->assertStringContainsString('1反以下で入力してください。', (string) $failures[0]['error']);
        $this->assertNotAbd((string) $failures[0]['content'].(string) ($failures[0]['error'] ?? ''));
        $this->assertNotAbd((string) $successes[0]['content'].(string) ($successes[0]['success'] ?? ''));

        $this->assertSame(1, Receiving::query()->count());
        $receivingLines = ReceivingLine::query()->get();
        $this->assertCount(1, $receivingLines);
        $this->assertEqualsWithDelta(3.00, (float) $receivingLines[0]->qty_tan, 0.0001);

        $progress = GreigeProductionProgress::forLine($order->lines[0]->fresh());
        $this->assertEqualsWithDelta(4.00, (float) $progress['started_qty_tan'], 0.0001);
        $this->assertEqualsWithDelta(3.00, (float) $progress['received_qty_tan'], 0.0001);
        $this->assertTrue($progress['received_qty_tan'] <= $progress['started_qty_tan']);

        $this->assertSame($before['starts'], $this->receivingDataSnapshot()['starts']);
        $this->assertSame($before['start_lines'], $this->receivingDataSnapshot()['start_lines']);
        $this->assertSame($before['yarn_movements'], $this->receivingDataSnapshot()['yarn_movements']);
        $this->assertSame($before['yarn_allocations'], $this->receivingDataSnapshot()['yarn_allocations']);
        $this->assertSame(
            $before['start_lines'][0]['id'] ?? null,
            GreigeProductionStartLine::query()->value('id'),
        );
    }

    /**
     * 生機入荷の成功（入荷一覧へ戻る）かを返す。
     *
     * @param  array<string, mixed>  $response  ワーカーの応答
     * @return bool  成功なら true
     */
    private function isReceivingSuccess(array $response): bool
    {
        $location = (string) ($response['location'] ?? '');
        if ($location === '' || str_contains($location, 'create')) {
            return false;
        }

        return str_contains($location, '/receivings')
            && (int) ($response['status'] ?? 0) >= 300
            && (int) ($response['status'] ?? 0) < 400;
    }
}
