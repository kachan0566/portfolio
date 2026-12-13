<?php

namespace App\Models\Purchase;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * 生機の生産開始を1回押した記録を、表 greige_production_starts の1行として扱う。
 *
 * 明細ごとの数量は、この行ではなく開始実績の表が持つ。
 */
#[Fillable([
    'request_id',
    'purchase_order_id',
])]
class GreigeProductionStart extends Model
{
    /**
     * 発注IDを整数として読み書きする。
     *
     * 印 request_id は文字列のまま扱う。id と日時は、ここから任意の値で上書きしない。
     *
     * @return array<string, string> 列名と、Eloquentが使う型の対応
     */
    protected function casts(): array
    {
        return [
            'purchase_order_id' => 'integer',
        ];
    }

    /**
     * この開始登録が、どの発注（表 purchase_orders の1行）に属するかを取得する。
     *
     * purchase_order_id 列で PurchaseOrder を参照する。
     *
     * @return BelongsTo<PurchaseOrder, $this> 先は発注。$this はこの開始登録
     */
    public function purchaseOrder(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrder::class);
    }

    /**
     * この開始登録にひもづく明細ごとの実績を取得する。
     *
     * 表 greige_production_start_lines のうち、この登録の id を指す行だけを返す。
     *
     * @return HasMany<GreigeProductionStartLine, $this> 先は開始実績。$this はこの開始登録
     */
    public function lines(): HasMany
    {
        return $this->hasMany(GreigeProductionStartLine::class);
    }
}
