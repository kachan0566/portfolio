<?php

namespace Tests\Feature\Purchase;

use App\Support\Yarn\YarnMovementReference;
use App\Support\Yarn\YarnMovementType;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * 糸の増減表について、開始の消費の見分けと重複禁止の置き換えを確認する。
 *
 * 画面やモデルは使わず、データベースへ直接保存する。
 * 判定用の列は指定しない。準備データは、各テストで必要な行だけを作り直す。
 */
class GreigeProductionStartYarnMovementConstraintTest extends TestCase
{
    use RefreshDatabase;

    /** 開始登録Pの印 */
    private const REQUEST_ID_P = '11111111-1111-1111-1111-111111111111';

    /** 開始登録Qの印 */
    private const REQUEST_ID_Q = '22222222-2222-2222-2222-222222222222';

    /** 入荷を表す記録の参照先。入荷明細の行は作らない */
    private const RECEIVING_REFERENCE_ID = 101;

    /** 参照の種類だけ空にする調整の参照先 */
    private const NULL_TYPE_REFERENCE_ID = 101;

    /** 正しい消費の数量 */
    private const QTY_CONSUMPTION = '-5.000';

    /** 別の糸の消費数量 */
    private const QTY_CONSUMPTION_OTHER_YARN = '-1.500';

    /** 同じ糸の重複を試す数量 */
    private const QTY_CONSUMPTION_DUPLICATE = '-9.000';

    /** 正しい入荷の数量 */
    private const QTY_RECEIVING = '10.000';

    /** 入荷の2件目の数量 */
    private const QTY_RECEIVING_OTHER = '20.000';

    /** 正しい調整の数量 */
    private const QTY_ADJUSTMENT = '1.000';

    /** 調整の2件目の数量 */
    private const QTY_ADJUSTMENT_OTHER = '2.000';

    /** 参照の種類だけ空にする調整の数量 */
    private const QTY_ADJUSTMENT_NULL_TYPE = '3.000';

    /** 参照の種類だけ空にする調整の2件目 */
    private const QTY_ADJUSTMENT_NULL_TYPE_OTHER = '4.000';

    /** 消費の日付 */
    private const CONSUMPTION_DATE = '2026-12-14';

    /** 入荷と調整の日付 */
    private const RECEIVING_DATE = '2026-12-01';

    /** 糸の増減表の重複禁止を置き換えるマイグレーション */
    private const DEDUPE_MIGRATION = 'migrations/2026_12_14_000001_replace_yarn_stock_movement_dedupe_constraint.php';

    /**
     * 定数・計算列・索引・外部キーと、制約を置き換える順が設計と一致する。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_reference_definition_and_constraint_replacement(): void
    {
        $this->assertSame('greige_production_start', YarnMovementReference::GREIGE_PRODUCTION_START);

        $columns = [];
        foreach (Schema::getColumns('yarn_stock_movements') as $column) {
            $columns[$column['name']] = $column;
        }

        $this->assertArrayHasKey('dedupe_material_key', $columns);
        $this->assertArrayHasKey('material_id', $columns);
        $this->assertNotNull($columns['dedupe_material_key']['generation']);
        $this->assertFalse($columns['dedupe_material_key']['nullable']);
        $this->assertSame(
            $columns['material_id']['type_name'],
            $columns['dedupe_material_key']['type_name']
        );
        $this->assertNotContains('greige_production_start_id', array_keys($columns));

        $fourColumnUnique = $this->indexesMatching(
            'yarn_stock_movements',
            ['reference_type', 'reference_id', 'movement_type', 'dedupe_material_key']
        );
        $this->assertCount(1, $fourColumnUnique);
        $this->assertTrue($fourColumnUnique[0]['unique']);
        $this->assertFalse($fourColumnUnique[0]['primary']);

        $oldThreeColumnUnique = array_filter(
            $this->indexesMatching(
                'yarn_stock_movements',
                ['reference_type', 'reference_id', 'movement_type']
            ),
            fn (array $index): bool => $index['unique'] === true
        );
        $this->assertCount(0, $oldThreeColumnUnique);

        $searchIndexes = $this->indexesMatching(
            'yarn_stock_movements',
            ['reference_type', 'reference_id']
        );
        $this->assertNotSame([], $searchIndexes);
        foreach ($searchIndexes as $index) {
            $this->assertFalse($index['unique']);
            $this->assertFalse($index['primary']);
        }

        foreach (Schema::getForeignKeys('yarn_stock_movements') as $foreignKey) {
            $this->assertNotSame('greige_production_starts', $foreignKey['foreign_table']);
            $this->assertNotContains('dedupe_material_key', $foreignKey['columns']);
            $this->assertNotContains('greige_production_start_id', $foreignKey['columns']);
        }

        $source = file_get_contents(database_path(self::DEDUPE_MIGRATION));
        $this->assertNotFalse($source);
        $upStart = strpos($source, 'function up(): void');
        $downStart = strpos($source, 'function down(): void');
        $this->assertNotFalse($upStart);
        $this->assertNotFalse($downStart);
        $upSource = substr($source, $upStart, $downStart - $upStart);
        $uniquePos = strpos(
            $upSource,
            "['reference_type', 'reference_id', 'movement_type', 'dedupe_material_key']"
        );
        $dropPos = strpos($upSource, 'dropUnique');
        $this->assertNotFalse($uniquePos);
        $this->assertNotFalse($dropPos);
        $this->assertLessThan($dropPos, $uniquePos);
        $this->assertStringContainsString('yarn_movements_ref_type_unique', $source);

        $originalYarn = file_get_contents(database_path(
            'migrations/2026_07_16_000001_create_cost_and_yarn_tables.php'
        ));
        $this->assertNotFalse($originalYarn);
        $this->assertStringContainsString('yarn_movements_ref_type_unique', $originalYarn);
        $this->assertStringNotContainsString('dedupe_material_key', $originalYarn);

        $startTables = file_get_contents(database_path(
            'migrations/2026_12_13_000001_create_greige_production_start_tables.php'
        ));
        $this->assertNotFalse($startTables);
        $this->assertStringNotContainsString('yarn_stock_movements', $startTables);
        $this->assertStringNotContainsString('dedupe_material_key', $startTables);
    }

    /**
     * 同じ開始登録でも、糸が違えば消費を両方残し、判定用の値は各糸IDになる。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_same_start_different_yarns_are_saved(): void
    {
        $startId = $this->insertStartP();
        $yarnAId = $this->insertYarn('テスト糸A');
        $yarnBId = $this->insertYarn('テスト糸B');

        $firstId = $this->insertConsumption($startId, $yarnAId, self::QTY_CONSUMPTION);
        $secondId = $this->insertConsumption($startId, $yarnBId, self::QTY_CONSUMPTION_OTHER_YARN);

        $this->assertSame(2, DB::table('yarn_stock_movements')->count());
        $first = DB::table('yarn_stock_movements')->where('id', $firstId)->first();
        $second = DB::table('yarn_stock_movements')->where('id', $secondId)->first();
        $this->assertNotNull($first);
        $this->assertNotNull($second);
        $this->assertSame(YarnMovementReference::GREIGE_PRODUCTION_START, $first->reference_type);
        $this->assertSame(YarnMovementReference::GREIGE_PRODUCTION_START, $second->reference_type);
        $this->assertSame($startId, (int) $first->reference_id);
        $this->assertSame($startId, (int) $second->reference_id);
        $this->assertSame(YarnMovementType::CONSUMPTION, $first->movement_type);
        $this->assertSame(YarnMovementType::CONSUMPTION, $second->movement_type);
        $this->assertQtyKg(self::QTY_CONSUMPTION, $first->qty_kg);
        $this->assertQtyKg(self::QTY_CONSUMPTION_OTHER_YARN, $second->qty_kg);
        $this->assertSame($yarnAId, (int) $first->dedupe_material_key);
        $this->assertSame($yarnBId, (int) $second->dedupe_material_key);
    }

    /**
     * 同じ開始登録・同じ糸の消費の2件目は拒否し、先の行は変えない。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_same_start_same_yarn_is_rejected(): void
    {
        $startId = $this->insertStartP();
        $yarnAId = $this->insertYarn('テスト糸A');
        $firstId = $this->insertConsumption($startId, $yarnAId, self::QTY_CONSUMPTION);

        $this->assertDuplicateRejected(function () use ($startId, $yarnAId): void {
            $this->insertConsumption($startId, $yarnAId, self::QTY_CONSUMPTION_DUPLICATE);
        });

        $this->assertSame(1, DB::table('yarn_stock_movements')->count());
        $first = DB::table('yarn_stock_movements')->where('id', $firstId)->first();
        $this->assertNotNull($first);
        $this->assertQtyKg(self::QTY_CONSUMPTION, $first->qty_kg);
        $this->assertSame($yarnAId, (int) $first->dedupe_material_key);
    }

    /**
     * 糸入荷は判定用の値が 0 になり、糸が違っても同じ入荷明細の増加は拒否する。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_existing_yarn_receiving_duplicate_is_rejected(): void
    {
        $yarnAId = $this->insertYarn('テスト糸A');
        $yarnBId = $this->insertYarn('テスト糸B');
        $firstId = $this->insertReceiving($yarnAId, self::QTY_RECEIVING);

        $first = DB::table('yarn_stock_movements')->where('id', $firstId)->first();
        $this->assertNotNull($first);
        $this->assertSame(0, (int) $first->dedupe_material_key);

        $this->assertDuplicateRejected(function () use ($yarnBId): void {
            $this->insertReceiving($yarnBId, self::QTY_RECEIVING_OTHER);
        });

        $this->assertSame(1, DB::table('yarn_stock_movements')->count());
        $first = DB::table('yarn_stock_movements')->where('id', $firstId)->first();
        $this->assertNotNull($first);
        $this->assertQtyKg(self::QTY_RECEIVING, $first->qty_kg);
        $this->assertSame(0, (int) $first->dedupe_material_key);
    }

    /**
     * 変更前の表に入荷と調整を入れてから変更を当てても、既存列の値は残り、判定用の値は 0 になる。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_existing_rows_are_kept_when_constraint_is_replaced(): void
    {
        $yarnAId = $this->insertYarn('テスト糸A');
        $this->recreateYarnStockMovementsWithOldConstraint();

        $receivingId = $this->insertReceiving($yarnAId, self::QTY_RECEIVING);
        $adjustmentId = $this->insertAdjustment($yarnAId, self::QTY_ADJUSTMENT);
        $before = [
            $this->movementSnapshot(
                DB::table('yarn_stock_movements')->where('id', $receivingId)->first()
            ),
            $this->movementSnapshot(
                DB::table('yarn_stock_movements')->where('id', $adjustmentId)->first()
            ),
        ];

        $migration = require database_path(self::DEDUPE_MIGRATION);
        $this->assertIsObject($migration);
        $migration->up();

        $this->assertSame(2, DB::table('yarn_stock_movements')->count());
        $receiving = DB::table('yarn_stock_movements')->where('id', $receivingId)->first();
        $adjustment = DB::table('yarn_stock_movements')->where('id', $adjustmentId)->first();
        $this->assertSame($before[0], $this->movementSnapshot($receiving));
        $this->assertSame($before[1], $this->movementSnapshot($adjustment));
        $this->assertSame(0, (int) $receiving->dedupe_material_key);
        $this->assertSame(0, (int) $adjustment->dedupe_material_key);
    }

    /**
     * 開始登録が違えば、同じ糸・同じ数量の消費を両方残す。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_different_starts_same_yarn_are_saved(): void
    {
        $starts = $this->insertStartPAndQ();
        $yarnAId = $this->insertYarn('テスト糸A');

        $firstId = $this->insertConsumption($starts['p'], $yarnAId, self::QTY_CONSUMPTION);
        $secondId = $this->insertConsumption($starts['q'], $yarnAId, self::QTY_CONSUMPTION);

        $this->assertSame(2, DB::table('yarn_stock_movements')->count());
        $first = DB::table('yarn_stock_movements')->where('id', $firstId)->first();
        $second = DB::table('yarn_stock_movements')->where('id', $secondId)->first();
        $this->assertNotNull($first);
        $this->assertNotNull($second);
        $this->assertSame($starts['p'], (int) $first->reference_id);
        $this->assertSame($starts['q'], (int) $second->reference_id);
        $this->assertSame($yarnAId, (int) $first->dedupe_material_key);
        $this->assertSame($yarnAId, (int) $second->dedupe_material_key);
    }

    /**
     * 参照列のいずれかが空の記録は保存でき、同じ組み合わせでも重複禁止では拒否されない。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_null_reference_columns_are_not_rejected_as_duplicates(): void
    {
        $yarnAId = $this->insertYarn('テスト糸A');

        $firstId = $this->insertAdjustment($yarnAId, self::QTY_ADJUSTMENT);
        $secondId = $this->insertAdjustment($yarnAId, self::QTY_ADJUSTMENT_OTHER);
        $thirdId = $this->insertMovement([
            'material_id' => $yarnAId,
            'movement_type' => YarnMovementType::ADJUSTMENT,
            'qty_kg' => self::QTY_ADJUSTMENT_NULL_TYPE,
            'reference_type' => null,
            'reference_id' => self::NULL_TYPE_REFERENCE_ID,
            'movement_date' => self::RECEIVING_DATE,
        ]);
        $fourthId = $this->insertMovement([
            'material_id' => $yarnAId,
            'movement_type' => YarnMovementType::ADJUSTMENT,
            'qty_kg' => self::QTY_ADJUSTMENT_NULL_TYPE_OTHER,
            'reference_type' => null,
            'reference_id' => self::NULL_TYPE_REFERENCE_ID,
            'movement_date' => self::RECEIVING_DATE,
        ]);

        $this->assertSame(4, DB::table('yarn_stock_movements')->count());
        foreach ([$firstId, $secondId, $thirdId, $fourthId] as $id) {
            $row = DB::table('yarn_stock_movements')->where('id', $id)->first();
            $this->assertNotNull($row);
            $this->assertSame(0, (int) $row->dedupe_material_key);
        }
    }

    /**
     * 開始登録Pを1件入れ、その id を返す。
     *
     * @return int 開始登録Pの id
     */
    private function insertStartP(): int
    {
        return $this->insertStart(self::REQUEST_ID_P);
    }

    /**
     * 同じ発注に開始登録PとQを入れ、その id を返す。
     *
     * @return array{p: int, q: int} 開始登録PとQの id
     */
    private function insertStartPAndQ(): array
    {
        $purchaseOrderId = $this->insertPurchaseOrder();

        return [
            'p' => $this->insertStart(self::REQUEST_ID_P, $purchaseOrderId),
            'q' => $this->insertStart(self::REQUEST_ID_Q, $purchaseOrderId),
        ];
    }

    /**
     * 開始登録を1件入れ、その id を返す。
     *
     * @param  string  $requestId  登録操作の印
     * @param  int|null  $purchaseOrderId  対象発注。未指定なら新しく作る
     * @return int  開始登録の id
     */
    private function insertStart(string $requestId, ?int $purchaseOrderId = null): int
    {
        $purchaseOrderId ??= $this->insertPurchaseOrder();

        return (int) DB::table('greige_production_starts')->insertGetId([
            'request_id' => $requestId,
            'purchase_order_id' => $purchaseOrderId,
            'created_at' => null,
            'updated_at' => null,
        ]);
    }

    /**
     * 生機発注を1件入れ、その id を返す。
     *
     * @return int  発注の id
     */
    private function insertPurchaseOrder(): int
    {
        $supplierId = (int) DB::table('suppliers')->insertGetId([
            'name' => 'テスト加工場',
            'type' => 'weaving',
        ]);
        $shipToId = (int) DB::table('ship_tos')->insertGetId([
            'name' => 'テスト納品先',
            'type' => 'warehouse',
        ]);

        return (int) DB::table('purchase_orders')->insertGetId([
            'code' => 'PO-S1-001',
            'type' => 'greige',
            'status' => 'ordered',
            'supplier_id' => $supplierId,
            'ship_to_id' => $shipToId,
            'order_date' => '2026-12-01',
            'due_date' => '2026-12-20',
        ]);
    }

    /**
     * 糸マスタを1件入れ、その id を返す。
     *
     * @param  string  $name  糸の名前
     * @return int  糸の id
     */
    private function insertYarn(string $name): int
    {
        return (int) DB::table('materials')->insertGetId([
            'name' => $name,
            'unit' => 'kg',
        ]);
    }

    /**
     * 開始の消費を1件入れ、その id を返す。
     *
     * @param  int  $startId  開始登録の id
     * @param  int  $yarnId  糸の id
     * @param  string  $qtyKg  数量
     * @return int  増減記録の id
     */
    private function insertConsumption(int $startId, int $yarnId, string $qtyKg): int
    {
        return $this->insertMovement([
            'material_id' => $yarnId,
            'movement_type' => YarnMovementType::CONSUMPTION,
            'qty_kg' => $qtyKg,
            'reference_type' => YarnMovementReference::GREIGE_PRODUCTION_START,
            'reference_id' => $startId,
            'movement_date' => self::CONSUMPTION_DATE,
        ]);
    }

    /**
     * 糸入荷の増加を1件入れ、その id を返す。
     *
     * @param  int  $yarnId  糸の id
     * @param  string  $qtyKg  数量
     * @return int  増減記録の id
     */
    private function insertReceiving(int $yarnId, string $qtyKg): int
    {
        return $this->insertMovement([
            'material_id' => $yarnId,
            'movement_type' => YarnMovementType::RECEIVING,
            'qty_kg' => $qtyKg,
            'reference_type' => YarnMovementReference::RECEIVING_LINE,
            'reference_id' => self::RECEIVING_REFERENCE_ID,
            'movement_date' => self::RECEIVING_DATE,
        ]);
    }

    /**
     * 参照先IDが空の調整を1件入れ、その id を返す。
     *
     * @param  int  $yarnId  糸の id
     * @param  string  $qtyKg  数量
     * @return int  増減記録の id
     */
    private function insertAdjustment(int $yarnId, string $qtyKg): int
    {
        return $this->insertMovement([
            'material_id' => $yarnId,
            'movement_type' => YarnMovementType::ADJUSTMENT,
            'qty_kg' => $qtyKg,
            'reference_type' => YarnMovementReference::MANUAL,
            'reference_id' => null,
            'movement_date' => self::RECEIVING_DATE,
        ]);
    }

    /**
     * 糸の増減を1件入れ、その id を返す。
     *
     * 判定用の列は指定しない。日時は空にする。
     *
     * @param  array<string, mixed>  $values  入れる列と値
     * @return int  増減記録の id
     */
    private function insertMovement(array $values): int
    {
        return (int) DB::table('yarn_stock_movements')->insertGetId(array_merge([
            'note' => null,
            'created_at' => null,
            'updated_at' => null,
        ], $values));
    }

    /**
     * 糸の増減表だけを、変更前の重複禁止で作り直す。
     *
     * 重複禁止の名前は yarn_movements_ref_type_unique にする。
     *
     * @return void 表を作り直すだけで、値は返さない
     */
    private function recreateYarnStockMovementsWithOldConstraint(): void
    {
        Schema::drop('yarn_stock_movements');
        Schema::create('yarn_stock_movements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('material_id')->constrained()->restrictOnDelete();
            $table->string('movement_type', 32);
            $table->decimal('qty_kg', 12, 3);
            $table->string('reference_type', 32)->nullable();
            $table->unsignedBigInteger('reference_id')->nullable();
            $table->date('movement_date');
            $table->text('note')->nullable();
            $table->timestamps();

            $table->index('material_id');
            $table->index('movement_date');
            $table->index(['reference_type', 'reference_id']);
            $table->unique(
                ['reference_type', 'reference_id', 'movement_type'],
                'yarn_movements_ref_type_unique',
            );
        });
    }

    /**
     * 移行の前後で比べる既存列だけを取り出す。
     *
     * @param  object|null  $row  増減記録1件
     * @return array{
     *     id: int,
     *     material_id: int,
     *     movement_type: string,
     *     qty_kg: float,
     *     reference_type: string|null,
     *     reference_id: int|null,
     *     movement_date: string,
     *     note: string|null
     * } 控える既存列
     */
    private function movementSnapshot(?object $row): array
    {
        $this->assertNotNull($row);

        return [
            'id' => (int) $row->id,
            'material_id' => (int) $row->material_id,
            'movement_type' => (string) $row->movement_type,
            'qty_kg' => (float) $row->qty_kg,
            'reference_type' => $row->reference_type === null ? null : (string) $row->reference_type,
            'reference_id' => $row->reference_id === null ? null : (int) $row->reference_id,
            'movement_date' => (string) $row->movement_date,
            'note' => $row->note === null ? null : (string) $row->note,
        ];
    }

    /**
     * 指定した列の組に付いている索引を返す。
     *
     * @param  string  $table  表名
     * @param  list<string>  $columns  列の順
     * @return list<array{columns: list<string>, unique: bool, primary: bool}> 一致した索引
     */
    private function indexesMatching(string $table, array $columns): array
    {
        $matched = [];
        foreach (Schema::getIndexes($table) as $index) {
            if ($index['columns'] !== $columns) {
                continue;
            }
            $matched[] = [
                'columns' => $index['columns'],
                'unique' => (bool) $index['unique'],
                'primary' => (bool) $index['primary'],
            ];
        }

        return $matched;
    }

    /**
     * 数量が、仕様の値と同じであることを確認する。
     *
     * @param  string  $expected  仕様の数量
     * @param  mixed  $actual  読み戻した数量
     * @return void 合否は PHPUnit のアサーションで判定する
     */
    private function assertQtyKg(string $expected, mixed $actual): void
    {
        $this->assertEqualsWithDelta((float) $expected, (float) $actual, 0.0001);
    }

    /**
     * 保存が、新しい4列の重複禁止で拒否されることを確認する。
     *
     * @param  callable(): void  $operation  拒否される操作
     * @return void 合否は PHPUnit のアサーションで判定する
     */
    private function assertDuplicateRejected(callable $operation): void
    {
        try {
            $operation();
            $this->fail('保存が拒否されなかった');
        } catch (QueryException $exception) {
            $this->assertStringContainsString('UNIQUE constraint failed', $exception->getMessage());
            $this->assertStringContainsString('dedupe_material_key', $exception->getMessage());
        }
    }
}
