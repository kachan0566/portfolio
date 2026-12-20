<?php

namespace Tests\Feature\Purchase;

use App\Support\Purchase\PurchaseOrderStatus;
use App\Support\Purchase\PurchaseOrderType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * 生機の発注編集画面で、工程・状態の選択欄を出さず、ボタンを出し分けることを確認する。
 *
 * 順番1（画面の出し方）。保存の禁止や正式化の書き込みは、ここでは見ない。
 */
class GreigePurchaseMaintenanceEditScreenTest extends TestCase
{
    use RefreshDatabase;
    use PreparesGreigePurchaseMaintenance;

    /**
     * S5-03-01: 開始前の正式な生機では、工程と状態の選択欄を出さない。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_unstarted_greige_edit_hides_stage_and_status_selects(): void
    {
        $order = $this->makeUnstartedOfficialGreige()['order'];

        $html = $this->get(route('purchases.edit', $order->id))->assertOk()->getContent();

        $this->assertGreigeEditHidesManualSelects($html);
        $this->assertStringContainsString('発注済', $html);
        $this->assertStringContainsString('>数量</label>', $html);
        $this->assertStringContainsString('>キャンセル</button>', $html);
        $this->assertStringContainsString('詳細に戻る', $html);
        $this->assertStringNotContainsString('正式な発注にする', $html);
    }

    /**
     * S5-03-01: 開始後の生機でも、工程と状態の選択欄を出さない。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_started_greige_edit_hides_stage_and_status_selects(): void
    {
        $order = $this->makeStartedOfficialGreige()['order'];

        $html = $this->get(route('purchases.edit', $order->id))->assertOk()->getContent();

        $this->assertGreigeEditHidesManualSelects($html);
        $this->assertStringContainsString('発注済', $html);
        $this->assertStringContainsString('>数量</label>', $html);
        $this->assertStringNotContainsString('name="_method" value="DELETE"', $html);
        $this->assertStringNotContainsString('>キャンセル</button>', $html);
        $this->assertStringNotContainsString('正式な発注にする', $html);
        $this->assertStringContainsString('詳細に戻る', $html);
    }

    /**
     * S5-04-01 の表示: 下書きにだけ「正式な発注にする」を出す。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_draft_greige_edit_shows_confirm_button(): void
    {
        $draft = $this->makeDraftGreige()['order'];
        $ordered = $this->makeUnstartedOfficialGreige()['order'];

        $draftHtml = $this->get(route('purchases.edit', $draft->id))->assertOk()->getContent();
        $orderedHtml = $this->get(route('purchases.edit', $ordered->id))->assertOk()->getContent();

        $this->assertGreigeEditHidesManualSelects($draftHtml);
        $this->assertStringContainsString('下書き', $draftHtml);
        $this->assertStringContainsString('正式な発注にする', $draftHtml);
        $this->assertStringContainsString('name="save_action" value="confirm"', $draftHtml);
        $this->assertStringContainsString('>キャンセル</button>', $draftHtml);

        $this->assertStringNotContainsString('正式な発注にする', $orderedHtml);
    }

    /**
     * 糸・製品の編集では、状態セレクトを残す。
     *
     * R-11-01 の本確認はスライス5のあと。ここでは生機向けの非表示が製品にかからないことだけ見る。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_product_edit_keeps_status_select(): void
    {
        $order = $this->makeOrder(
            PurchaseOrderType::PRODUCT,
            PurchaseOrderStatus::ORDERED,
            [['qty_tan' => '10.00']],
        );

        $html = $this->get(route('purchases.edit', $order->id))->assertOk()->getContent();

        $this->assertMatchesRegularExpression('/<select[^>]*name="status"/', $html);
        $this->assertStringNotContainsString('正式な発注にする', $html);
    }

    /**
     * 生機の編集HTMLに、工程・状態の選択欄が無いことを確認する。
     *
     * hidden の status は残してよい。見るのは select と工程の name。
     *
     * @param  string  $html  編集画面の HTML
     * @return void  無ければ失敗させる
     */
    private function assertGreigeEditHidesManualSelects(string $html): void
    {
        $this->assertDoesNotMatchRegularExpression('/<select[^>]*name="status"/', $html);
        $this->assertStringNotContainsString('name="stage"', $html);
        $this->assertStringNotContainsString('name="line_stages', $html);
        $this->assertStringNotContainsString('織編機投入済', $html);
        $this->assertStringContainsString('type="hidden" name="status"', $html);
    }
}
