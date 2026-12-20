<?php

namespace Tests\Feature\Purchase;

use App\Models\Purchase\PurchaseOrder;
use App\Support\Purchase\PurchaseOrderStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * スライス5のあとの許可外項目と CSRF を確認する。
 *
 * NF-02-01（付随編集・下書き正式化）と NF-02-02（発注編集・一覧更新）。
 * 開始・生機入荷・糸入荷の許可外と、開始の CSRF はここでは見ない。
 */
class GreigePurchaseMaintenanceSecurityTest extends TestCase
{
    use RefreshDatabase;
    use PreparesGreigePurchaseMaintenance;

    /**
     * NF-02-01（付随編集）: 許可外項目があれば全体を拒否する。余分が無い送信は通す。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_started_greige_update_rejects_disallowed_keys(): void
    {
        $prepared = $this->makeStartedOfficialGreige();
        $order = $prepared['order'];
        $before = $this->snapshot($order);
        $valid = $this->ancillaryBody(
            $prepared['supplier_b']->id,
            $prepared['ship_to_b']->id,
        );

        $withExtra = $valid;
        $withExtra['started_at'] = '2026-12-18';
        $rejected = $this->from(route('purchases.edit', $order->id))
            ->put(route('purchases.update', $order->id), $withExtra);
        $rejected->assertForbidden();
        $this->assertRejectedWithoutAbd($rejected);
        $this->assertSame($before, $this->snapshot($order));

        $accepted = $this->from(route('purchases.edit', $order->id))
            ->put(route('purchases.update', $order->id), $valid);
        $accepted->assertSessionHasNoErrors();
        $accepted->assertRedirect(route('purchases.show', $order->id));
        $this->assertAncillarySaved($order, $prepared);
    }

    /**
     * NF-02-01（下書き正式化）: 許可外項目があれば全体を拒否する。余分が無い送信は通す。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_draft_confirm_rejects_disallowed_keys(): void
    {
        $draft = $this->makeDraftGreige();
        $order = $draft['order'];
        $before = $this->snapshot($order);
        $valid = $this->confirmBody($order);

        $withExtra = $valid;
        $withExtra['started_at'] = '2026-12-18';
        $rejected = $this->from(route('purchases.edit', $order->id))
            ->put(route('purchases.update', $order->id), $withExtra);
        $rejected->assertForbidden();
        $this->assertRejectedWithoutAbd($rejected);
        $afterReject = $this->snapshot($order);
        $this->assertSame($before, $afterReject);
        $this->assertSame(PurchaseOrderStatus::DRAFT, $afterReject['status']);
        $this->assertSame(0, $afterReject['start_count']);

        $accepted = $this->from(route('purchases.edit', $order->id))
            ->put(route('purchases.update', $order->id), $valid);
        $accepted->assertSessionHasNoErrors();
        $accepted->assertRedirect(route('purchases.show', $order->id));
        $this->assertSame(
            PurchaseOrderStatus::ORDERED,
            (string) $order->fresh()->status
        );
        $this->assertSame($before['allocation_id'], $this->snapshot($order)['allocation_id']);
        $this->assertSame('100.000', $this->snapshot($order)['allocation_qty']);
        $this->assertSame(0, $this->snapshot($order)['start_count']);
    }

    /**
     * NF-02-02（発注編集）: CSRF の確認値がなければ更新を拒否する。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_started_greige_update_rejects_missing_csrf_token(): void
    {
        $prepared = $this->makeStartedOfficialGreige();
        $order = $prepared['order'];
        $before = $this->snapshot($order);
        $this->enableCsrfProtection();
        $this->get(route('purchases.edit', $order->id))->assertOk();

        $withoutToken = $this->ancillaryPostBody(
            $prepared['supplier_b']->id,
            $prepared['ship_to_b']->id,
        );
        $this->assertCsrfRejected(
            $this->from(route('purchases.edit', $order->id))
                ->post(route('purchases.update', $order->id), $withoutToken),
            $order,
            $before,
        );

        $withToken = $withoutToken;
        $withToken['_token'] = csrf_token();
        $accepted = $this->from(route('purchases.edit', $order->id))
            ->post(route('purchases.update', $order->id), $withToken);
        $accepted->assertSessionHasNoErrors();
        $accepted->assertRedirect(route('purchases.show', $order->id));
        $this->assertAncillarySaved($order, $prepared);
    }

    /**
     * NF-02-02（一覧更新）: CSRF の確認値がなければ更新を拒否する。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_patch_arrival_rejects_missing_csrf_token(): void
    {
        $prepared = $this->makeStartedOfficialGreige();
        $order = $prepared['order'];
        $before = $this->snapshot($order);
        $this->enableCsrfProtection();
        $this->get(route('purchases.index'))->assertOk();

        $withoutToken = [
            '_method' => 'PATCH',
            'expected_arrival_date' => '2026-12-22',
            'arrival_memo' => '保存後メモ',
        ];
        $this->assertCsrfRejected(
            $this->from(route('purchases.index'))
                ->post(route('purchases.patch-arrival', $order->id), $withoutToken),
            $order,
            $before,
        );

        $withToken = $withoutToken;
        $withToken['_token'] = csrf_token();
        $accepted = $this->from(route('purchases.index'))
            ->post(route('purchases.patch-arrival', $order->id), $withToken);
        $accepted->assertSessionHasNoErrors();
        $accepted->assertRedirect(route('purchases.index'));
        $after = $this->snapshot($order);
        $this->assertSame('2026-12-22', $after['finish_date']);
        $this->assertSame('保存後メモ', $after['arrival_memo']);
        $this->assertSame($before['allocation_id'], $after['allocation_id']);
        $this->assertSame('60.000', $after['allocation_qty']);
    }

    /**
     * 画面の「正式な発注にする」が送る本文にする。status は今の下書きのまま。
     *
     * @param  PurchaseOrder  $order  下書きの発注
     * @return array<string, mixed>  save_action は confirm
     */
    private function confirmBody(PurchaseOrder $order): array
    {
        $order->loadMissing('lines');

        return [
            'supplier_id' => (int) $order->supplier_id,
            'ship_to_id' => (int) $order->ship_to_id,
            'order_date' => $order->order_date?->toDateString(),
            'due_date' => $order->due_date?->toDateString(),
            'finish_date' => $order->primaryLine()?->finish_date?->toDateString(),
            'arrival_memo' => (string) $order->arrival_memo,
            'status' => PurchaseOrderStatus::DRAFT,
            'save_action' => 'confirm',
        ];
    }

    /**
     * 付随の保存を、画面と同じ POST + PUT にするための本文にする。
     *
     * @param  int  $supplierId  保存後の依頼先
     * @param  int  $shipToId  保存後の出荷先
     * @return array<string, mixed>  _method は PUT。_token は付けない
     */
    private function ancillaryPostBody(int $supplierId, int $shipToId): array
    {
        $body = $this->ancillaryBody($supplierId, $shipToId);
        $body['_method'] = 'PUT';

        return $body;
    }

    /**
     * PHPUnit では外れる CSRF 保護を、この条件だけ有効にする。
     *
     * @return void 以降のリクエストで CSRF を見る
     */
    private function enableCsrfProtection(): void
    {
        $this->app['env'] = 'local';
    }

    /**
     * CSRF の拒否であり、A／B／D にも保存にもしないことを確認する。
     *
     * @param  TestResponse  $response  POST の応答
     * @param  PurchaseOrder  $order  対象発注
     * @param  array<string, mixed>  $before  操作前
     * @return void  違えば失敗させる
     */
    private function assertCsrfRejected(
        TestResponse $response,
        PurchaseOrder $order,
        array $before,
    ): void {
        $this->assertFalse($response->isSuccessful());
        $this->assertRejectedWithoutAbd($response);
        $this->assertSame($before, $this->snapshot($order));
    }
}
