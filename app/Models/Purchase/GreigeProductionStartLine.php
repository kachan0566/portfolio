<?php

namespace App\Models\Purchase;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * 生機の生産開始1回のうち、明細ごとの開始数量を、表 greige_production_start_lines の1行として扱う。
 *
 * どの開始登録かと、どの発注明細かは、それぞれの id で指す。
 */
#[Fillable([
    'greige_production_start_id',
    'purchase_order_line_id',
    'qty_tan',
])]
class GreigeProductionStartLine extends Model
{
    /**
     * 2つの参照IDを整数、今回開始反数を小数第2位として読み書きする。
     *
     * id と日時は、ここから任意の値で上書きしない。
     *
     * @return array<string, string> 列名と、Eloquentが使う型の対応
     */
    protected function casts(): array
    {
        return [
            'greige_production_start_id' => 'integer',
            'purchase_order_line_id' => 'integer',
            'qty_tan' => 'decimal:2',
        ];
    }

    /**
     * この実績が、どの開始登録（表 greige_production_starts の1行）に属するかを取得する。
     *
     * メソッド名は start だが、列名は greige_production_start_id なので、参照する列を明示する。
     *
     * @return BelongsTo<GreigeProductionStart, $this> 先は開始登録。$this はこの実績
     */
    public function start(): BelongsTo
    {
        return $this->belongsTo(GreigeProductionStart::class, 'greige_production_start_id');
    }

    /**
     * この実績が、どの発注明細（表 purchase_order_lines の1行）の開始数量かを取得する。
     *
     * purchase_order_line_id 列で PurchaseOrderLine を参照する。
     *
     * @return BelongsTo<PurchaseOrderLine, $this> 先は発注明細。$this はこの実績
     */
    public function purchaseOrderLine(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrderLine::class);
    }
}
