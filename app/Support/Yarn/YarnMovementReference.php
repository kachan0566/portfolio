<?php

namespace App\Support\Yarn;

/**
 * 糸の増減記録が、どの出来事を指すかを表す種類名。
 *
 * 表 yarn_stock_movements の reference_type に入れる値である。
 * 参照先の表への外部キーは持たず、種類名と reference_id の組み合わせで指す。
 */
final class YarnMovementReference
{
    /** 糸入荷。reference_id は入荷明細の id */
    public const RECEIVING_LINE = 'receiving_line';

    /** 手入力の調整。reference_id は空（NULL）にしてよい */
    public const MANUAL = 'manual';

    /** 生機の生産開始。reference_id は開始登録（greige_production_starts）の id */
    public const GREIGE_PRODUCTION_START = 'greige_production_start';
}
