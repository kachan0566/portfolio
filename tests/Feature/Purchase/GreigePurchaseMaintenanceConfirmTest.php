<?php

namespace Tests\Feature\Purchase;

use App\Models\Purchase\PurchaseOrder;
use App\Support\Purchase\PurchaseOrderStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * 下書きの生機を正式にしても、開始や引当の作り直しをしないことを確認する。
 *
 * 順番4（confirm）。開始後の保存・取消・一覧の保存はここでは見ない。
 */
class GreigePurchaseMaintenanceConfirmTest extends TestCase
{
    use RefreshDatabase;
    use PreparesGreigePurchaseMaintenance;

    /**
     * S5-04-01: 下書きを正式にし、開始や引当の作り直しはしない。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_draft_greige_confirm_keeps_allocations_and_does_not_start(): void
    {
        $draft = $this->makeDraftGreige();
        $ordered = $this->makeUnstartedOfficialGreige();
        $order = $draft['order'];
        $before = $this->snapshot($order);

        $draftHtml = $this->get(route('purchases.edit', $order->id))->assertOk()->getContent();
        $orderedHtml = $this->get(route('purchases.edit', $ordered['order']->id))->assertOk()->getContent();
        $this->assertStringContainsString('正式な発注にする', $draftHtml);
        $this->assertStringContainsString('name="save_action" value="confirm"', $draftHtml);
        $this->assertStringNotContainsString('正式な発注にする', $orderedHtml);

        $response = $this->from(route('purchases.edit', $order->id))
            ->put(route('purchases.update', $order->id), $this->confirmBody($order));

        $response->assertSessionHasNoErrors();
        $response->assertRedirect(route('purchases.show', $order->id));
        $response->assertSessionHas('success');

        $after = $this->snapshot($order);
        $this->assertSame(PurchaseOrderStatus::ORDERED, $after['status']);
        $this->assertSame('100.000', $after['allocation_qty']);
        $this->assertSame(0, $after['start_count']);
        $this->assertProductionUnchanged($before, $after);
    }

    /**
     * S5-04-02: 状態を正式に書けなければ、下書きのまま残す。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_draft_greige_stays_draft_when_status_cannot_save(): void
    {
        $draft = $this->makeDraftGreige();
        $order = $draft['order'];
        $before = $this->snapshot($order);
        $reachedFailPoint = false;
        PurchaseOrder::updating(function (PurchaseOrder $model) use (&$reachedFailPoint) {
            if ($model->isDirty('status')
                && (string) $model->status === PurchaseOrderStatus::ORDERED) {
                $reachedFailPoint = true;
                throw new \RuntimeException('test: stop status write');
            }
        });

        try {
            $response = $this->from(route('purchases.edit', $order->id))
                ->put(route('purchases.update', $order->id), $this->confirmBody($order));
        } finally {
            PurchaseOrder::getEventDispatcher()->forget(
                'eloquent.updating: '.PurchaseOrder::class
            );
        }

        $this->assertTrue($reachedFailPoint, '状態を正式に書く失敗位置に到達していない');
        $this->assertRejectedWithoutAbd($response);
        $response->assertValid(['status', 'finish_date', 'due_date', 'order_date']);
        $after = $this->snapshot($order);
        $this->assertSame($before, $after);
        $this->assertSame(PurchaseOrderStatus::DRAFT, $after['status']);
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
}
