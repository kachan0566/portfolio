<?php

use App\Support\Yarn\YarnMovementReference;
use App\Support\Yarn\YarnMovementType;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 糸の増減表の重複禁止を、開始の消費では糸ごとに1件を許す形へ置き換える。
 *
 * 判定用の列はデータベースが計算する。アプリからは書き込まない。
 * 既存行がある表にも足せるよう、その場で計算する列にする。保存される列にするかは設計が指定していない。
 * 新しい重複禁止を付けてから、旧い3列の制約を外す。検索用索引は触らない。
 */
return new class extends Migration
{
    /** 新しい重複禁止の名前。戻すときに外すためだけに付ける */
    private const NEW_UNIQUE = 'yarn_movements_ref_dedupe_unique';

    /** 置き換える前の重複禁止の名前 */
    private const OLD_UNIQUE = 'yarn_movements_ref_type_unique';

    /**
     * 判定用の列と新しい重複禁止を足してから、旧い重複禁止を外す。
     *
     * @return void 表の約束を変えるだけで、値は返さない
     */
    public function up(): void
    {
        Schema::table('yarn_stock_movements', function (Blueprint $table) {
            $table->unsignedBigInteger('dedupe_material_key')
                ->nullable(false)
                ->virtualAs($this->dedupeExpression());
        });

        Schema::table('yarn_stock_movements', function (Blueprint $table) {
            $table->unique(
                ['reference_type', 'reference_id', 'movement_type', 'dedupe_material_key'],
                self::NEW_UNIQUE,
            );
            $table->dropUnique(self::OLD_UNIQUE);
        });
    }

    /**
     * 旧い重複禁止を戻してから、新しい重複禁止と判定用の列を外す。
     *
     * 検証用DBで、この変更だけを取り消してやり直すときに使う。
     *
     * @return void 表の約束を戻すだけで、値は返さない
     */
    public function down(): void
    {
        Schema::table('yarn_stock_movements', function (Blueprint $table) {
            $table->unique(
                ['reference_type', 'reference_id', 'movement_type'],
                self::OLD_UNIQUE,
            );
            $table->dropUnique(self::NEW_UNIQUE);
        });

        Schema::table('yarn_stock_movements', function (Blueprint $table) {
            $table->dropColumn('dedupe_material_key');
        });
    }

    /**
     * 判定用の値を、データベースが計算するための式を返す。
     *
     * 開始の消費なら糸ID、それ以外は 0 にする。
     *
     * @return string 計算列に渡す SQL
     */
    private function dedupeExpression(): string
    {
        return sprintf(
            "CASE WHEN reference_type = '%s' AND movement_type = '%s' THEN material_id ELSE 0 END",
            YarnMovementReference::GREIGE_PRODUCTION_START,
            YarnMovementType::CONSUMPTION,
        );
    }
};
