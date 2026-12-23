<?php

namespace Database\Seeders;

use App\Models\Purchase\PurchaseOrder;
use App\Support\Purchase\PurchaseOrderStatus;
use App\Support\Purchase\PurchaseOrderType;
use Database\Seeders\Concerns\EnablesGreigeStartReadiness;
use Illuminate\Database\Seeder;
use RuntimeException;

/**
 * 検証用 MySQL（portfolio_verify）の既存発注へ、足りないレシピ・糸在庫・引当を足す。
 *
 * 入荷確認用は当初レシピ無しだった。残開始がある明細を開始できるようにする。
 * 引当なし・不足で止める確認用（PO-MAN-D-* / PO-MAN-SHORT）は触らない。
 * 開発用 portfolio では実行しない。
 */
class BackfillGreigeStartRecipesSeeder extends Seeder
{
    use EnablesGreigeStartReadiness;

    /** このシーダーだけが書いてよい接続先 */
    private const VERIFY_DATABASE = 'portfolio_verify';

    /**
     * 意図的に開始できない確認用。レシピや引当を足さない。
     *
     * @var list<string>
     */
    private const SKIP_CODES = [
        'PO-MAN-D-NONE',
        'PO-MAN-D-SHORT',
        'PO-MAN-SHORT',
    ];

    /**
     * 残開始がある生機発注へ、足りないレシピ・在庫・引当を足す。
     *
     * @return void 不足分だけ足す
     */
    public function run(): void
    {
        $this->assertVerifyDatabase();

        $orders = PurchaseOrder::query()
            ->where('type', PurchaseOrderType::GREIGE)
            ->whereIn('status', [
                PurchaseOrderStatus::ORDERED,
                PurchaseOrderStatus::PARTIAL,
            ])
            ->where('code', 'not like', 'PO-NFB-%')
            ->whereNotIn('code', self::SKIP_CODES)
            ->with('lines.greige')
            ->orderBy('id')
            ->get();

        $updated = 0;
        foreach ($orders as $order) {
            $this->enableRemainingProductionStart(
                $order,
                'Y-START-'.$order->code,
                '開始用糸 '.$order->code,
            );
            $updated++;
        }

        $this->command?->info('レシピ補完の対象発注: '.$updated.' 件');
    }

    /**
     * 接続先が検証用であることを確認する。開発用では止める。
     *
     * @return void 合わなければ例外
     */
    private function assertVerifyDatabase(): void
    {
        $name = (string) config('database.connections.mysql.database');
        if ($name !== self::VERIFY_DATABASE) {
            throw new RuntimeException(
                'このシーダーは '.$name.' では実行できない。DB_DATABASE を portfolio_verify にしてから再実行する。'
            );
        }
    }
}
