<?php

namespace Tests\Feature\Purchase;

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * 生機生産開始の2表について、列・採番・索引・制約を確認する。
 *
 * 画面やモデルは使わず、データベースへ直接保存する。
 * 準備データは、各テストで必要な行だけを作り直す。
 */
class GreigeProductionStartSchemaTest extends TestCase
{
    use RefreshDatabase;

    /** 正しい開始登録の印 */
    private const REQUEST_ID = '11111111-1111-1111-1111-111111111111';

    /** 比較用の別の印 */
    private const REQUEST_ID_OTHER = '22222222-2222-2222-2222-222222222222';

    /** 必須の拒否で、重複禁止と重ならないようにする印 */
    private const REQUEST_ID_DISTINCT = '33333333-3333-3333-3333-333333333333';

    /** 正しい開始実績の今回開始反数 */
    private const QTY_TAN = '1.25';

    /** 重複比較用の別数量 */
    private const QTY_TAN_OTHER = '2.50';

    /** このテストでは作らない参照先 */
    private const MISSING_ID = 999999;

    /**
     * 登録1回の表に、設計した列があり、id を指定せず保存すると別々の番号が付く。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_start_table_has_expected_columns_and_assigns_distinct_ids(): void
    {
        $purchaseOrderId = $this->insertPurchaseOrder();

        $this->assertSame(
            ['id', 'request_id', 'purchase_order_id', 'created_at', 'updated_at'],
            Schema::getColumnListing('greige_production_starts')
        );
        $this->assertColumnsNullable('greige_production_starts', [
            'id' => false,
            'request_id' => false,
            'purchase_order_id' => false,
            'created_at' => true,
            'updated_at' => true,
        ]);
        $this->assertPrimaryKeyIsId('greige_production_starts');

        $firstId = $this->insertStart($purchaseOrderId);
        $secondId = $this->insertStart($purchaseOrderId, self::REQUEST_ID_OTHER);

        $this->assertNotSame(0, $firstId);
        $this->assertNotSame(0, $secondId);
        $this->assertNotSame($firstId, $secondId);
    }

    /**
     * 開始実績の表に、設計した列があり、id を指定せず保存すると別々の番号が付く。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_start_line_table_has_expected_columns_and_assigns_distinct_ids(): void
    {
        $prepared = $this->insertCommonPreparation();
        $startId = $this->insertStart($prepared['purchase_order_id']);

        $this->assertSame(
            ['id', 'greige_production_start_id', 'purchase_order_line_id', 'qty_tan', 'created_at', 'updated_at'],
            Schema::getColumnListing('greige_production_start_lines')
        );
        $this->assertColumnsNullable('greige_production_start_lines', [
            'id' => false,
            'greige_production_start_id' => false,
            'purchase_order_line_id' => false,
            'qty_tan' => false,
            'created_at' => true,
            'updated_at' => true,
        ]);
        $this->assertPrimaryKeyIsId('greige_production_start_lines');

        $firstId = $this->insertStartLine($startId, $prepared['line1_id']);
        $secondId = $this->insertStartLine($startId, $prepared['line2_id']);

        $this->assertNotSame(0, $firstId);
        $this->assertNotSame(0, $secondId);
        $this->assertNotSame($firstId, $secondId);
    }

    /**
     * 両表の日時列は、空のまま保存して読み戻せる。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_timestamp_columns_accept_null(): void
    {
        $prepared = $this->insertCommonPreparation();
        $startId = $this->insertStart($prepared['purchase_order_id']);
        $lineId = $this->insertStartLine($startId, $prepared['line1_id']);

        $start = DB::table('greige_production_starts')->where('id', $startId)->first();
        $line = DB::table('greige_production_start_lines')->where('id', $lineId)->first();

        $this->assertNotNull($start);
        $this->assertNotNull($line);
        $this->assertNull($start->created_at);
        $this->assertNull($start->updated_at);
        $this->assertNull($line->created_at);
        $this->assertNull($line->updated_at);
    }

    /**
     * 開始登録の必須列が空だと、必須制約で拒否し、先に保存した行は残す。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_start_required_columns_reject_null(): void
    {
        $purchaseOrderId = $this->insertPurchaseOrder();
        $startId = $this->insertStart($purchaseOrderId);

        $this->assertRejected(function () use ($purchaseOrderId): void {
            DB::table('greige_production_starts')->insert([
                'request_id' => null,
                'purchase_order_id' => $purchaseOrderId,
                'created_at' => null,
                'updated_at' => null,
            ]);
        }, 'NOT NULL constraint failed');

        $this->assertRejected(function (): void {
            DB::table('greige_production_starts')->insert([
                'request_id' => self::REQUEST_ID_DISTINCT,
                'purchase_order_id' => null,
                'created_at' => null,
                'updated_at' => null,
            ]);
        }, 'NOT NULL constraint failed');

        $this->assertSame(1, DB::table('greige_production_starts')->count());
        $start = DB::table('greige_production_starts')->where('id', $startId)->first();
        $this->assertNotNull($start);
        $this->assertSame(self::REQUEST_ID, $start->request_id);
        $this->assertSame($purchaseOrderId, (int) $start->purchase_order_id);
    }

    /**
     * 開始実績の必須列が空だと、必須制約で拒否し、先に保存した行は残す。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_start_line_required_columns_reject_null(): void
    {
        $prepared = $this->insertCommonPreparation();
        $startId = $this->insertStart($prepared['purchase_order_id']);
        $lineId = $this->insertStartLine($startId, $prepared['line1_id']);

        $attempts = [
            ['greige_production_start_id' => null, 'purchase_order_line_id' => $prepared['line1_id'], 'qty_tan' => self::QTY_TAN],
            ['greige_production_start_id' => $startId, 'purchase_order_line_id' => null, 'qty_tan' => self::QTY_TAN],
            ['greige_production_start_id' => $startId, 'purchase_order_line_id' => $prepared['line1_id'], 'qty_tan' => null],
        ];
        foreach ($attempts as $row) {
            $this->assertRejected(function () use ($row): void {
                DB::table('greige_production_start_lines')->insert($row + [
                    'created_at' => null,
                    'updated_at' => null,
                ]);
            }, 'NOT NULL constraint failed');
        }

        $this->assertSame(1, DB::table('greige_production_start_lines')->count());
        $line = DB::table('greige_production_start_lines')->where('id', $lineId)->first();
        $this->assertNotNull($line);
        $this->assertSame($startId, (int) $line->greige_production_start_id);
        $this->assertSame($prepared['line1_id'], (int) $line->purchase_order_line_id);
        $this->assertSame(1.25, (float) $line->qty_tan);
    }

    /**
     * 同じ印の2件目は拒否し、別の印なら同じ発注でも保存できる。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_duplicate_request_id_is_rejected(): void
    {
        $purchaseOrderId = $this->insertPurchaseOrder();
        $startId = $this->insertStart($purchaseOrderId);

        $this->assertRejected(function () use ($purchaseOrderId): void {
            $this->insertStart($purchaseOrderId, self::REQUEST_ID);
        }, 'UNIQUE constraint failed');

        $secondId = $this->insertStart($purchaseOrderId, self::REQUEST_ID_OTHER);

        $this->assertNotSame($startId, $secondId);
        $this->assertSame(2, DB::table('greige_production_starts')->where('purchase_order_id', $purchaseOrderId)->count());
        $first = DB::table('greige_production_starts')->where('id', $startId)->first();
        $this->assertNotNull($first);
        $this->assertSame(self::REQUEST_ID, $first->request_id);
        $this->assertSame($purchaseOrderId, (int) $first->purchase_order_id);
    }

    /**
     * 同じ開始登録と同じ発注明細の2件目だけを拒否する。
     *
     * どちらかの id が違えば保存できる。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_duplicate_start_and_line_combination_is_rejected(): void
    {
        $prepared = $this->insertCommonPreparation();
        $startP = $this->insertStart($prepared['purchase_order_id'], self::REQUEST_ID);
        $startQ = $this->insertStart($prepared['purchase_order_id'], self::REQUEST_ID_OTHER);
        $firstLineId = $this->insertStartLine($startP, $prepared['line1_id'], self::QTY_TAN);

        $this->assertRejected(function () use ($startP, $prepared): void {
            $this->insertStartLine($startP, $prepared['line1_id'], self::QTY_TAN_OTHER);
        }, 'UNIQUE constraint failed');

        $this->insertStartLine($startP, $prepared['line2_id'], self::QTY_TAN);
        $this->insertStartLine($startQ, $prepared['line1_id'], self::QTY_TAN);

        $this->assertSame(3, DB::table('greige_production_start_lines')->count());
        $first = DB::table('greige_production_start_lines')->where('id', $firstLineId)->first();
        $this->assertNotNull($first);
        $this->assertSame(1.25, (float) $first->qty_tan);
    }

    /**
     * 存在しない発注・開始登録・発注明細を指す保存を、外部キーで拒否する。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_missing_foreign_keys_are_rejected(): void
    {
        $prepared = $this->insertCommonPreparation();
        $startId = $this->insertStart($prepared['purchase_order_id']);
        $lineId = $this->insertStartLine($startId, $prepared['line1_id']);

        $this->assertRejected(function (): void {
            DB::table('greige_production_starts')->insert([
                'request_id' => self::REQUEST_ID_DISTINCT,
                'purchase_order_id' => self::MISSING_ID,
                'created_at' => null,
                'updated_at' => null,
            ]);
        }, 'FOREIGN KEY constraint failed');
        $this->assertSame(1, DB::table('greige_production_starts')->count());
        $start = DB::table('greige_production_starts')->where('id', $startId)->first();
        $this->assertNotNull($start);
        $this->assertSame($prepared['purchase_order_id'], (int) $start->purchase_order_id);

        $this->assertRejected(function () use ($prepared): void {
            DB::table('greige_production_start_lines')->insert([
                'greige_production_start_id' => self::MISSING_ID,
                'purchase_order_line_id' => $prepared['line1_id'],
                'qty_tan' => self::QTY_TAN,
                'created_at' => null,
                'updated_at' => null,
            ]);
        }, 'FOREIGN KEY constraint failed');
        $this->assertSame(1, DB::table('greige_production_start_lines')->count());

        $this->assertRejected(function () use ($startId): void {
            DB::table('greige_production_start_lines')->insert([
                'greige_production_start_id' => $startId,
                'purchase_order_line_id' => self::MISSING_ID,
                'qty_tan' => self::QTY_TAN,
                'created_at' => null,
                'updated_at' => null,
            ]);
        }, 'FOREIGN KEY constraint failed');
        $this->assertSame(1, DB::table('greige_production_start_lines')->count());
        $line = DB::table('greige_production_start_lines')->where('id', $lineId)->first();
        $this->assertNotNull($line);
        $this->assertSame($startId, (int) $line->greige_production_start_id);
        $this->assertSame($prepared['line1_id'], (int) $line->purchase_order_line_id);
        $this->assertSame(1.25, (float) $line->qty_tan);
    }

    /**
     * 開始登録だけが指している発注の削除を、外部キーで拒否する。
     *
     * 明細は作らず、拒否理由が開始登録の参照だけになるようにする。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_deleting_referenced_purchase_order_is_rejected(): void
    {
        $parents = $this->insertSupplierAndShipTo();
        $purchaseOrderId = $this->insertPurchaseOrder('PO-S1-002', $parents['supplier_id'], $parents['ship_to_id']);
        $startId = $this->insertStart($purchaseOrderId);

        $this->assertRejected(function () use ($purchaseOrderId): void {
            DB::table('purchase_orders')->where('id', $purchaseOrderId)->delete();
        }, 'FOREIGN KEY constraint failed');

        $this->assertSame(1, DB::table('purchase_orders')->where('id', $purchaseOrderId)->count());
        $start = DB::table('greige_production_starts')->where('id', $startId)->first();
        $this->assertNotNull($start);
        $this->assertSame($purchaseOrderId, (int) $start->purchase_order_id);
    }

    /**
     * 実績が指している開始登録の削除を、外部キーで拒否する。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_deleting_referenced_start_is_rejected(): void
    {
        $prepared = $this->insertCommonPreparation();
        $startId = $this->insertStart($prepared['purchase_order_id']);
        $lineId = $this->insertStartLine($startId, $prepared['line1_id']);

        $this->assertRejected(function () use ($startId): void {
            DB::table('greige_production_starts')->where('id', $startId)->delete();
        }, 'FOREIGN KEY constraint failed');

        $this->assertSame(1, DB::table('greige_production_starts')->where('id', $startId)->count());
        $this->assertSame(1, DB::table('greige_production_start_lines')->where('id', $lineId)->count());
        $this->assertSame(1, DB::table('purchase_orders')->where('id', $prepared['purchase_order_id'])->count());
        $this->assertSame(1, DB::table('purchase_order_lines')->where('id', $prepared['line1_id'])->count());
        $line = DB::table('greige_production_start_lines')->where('id', $lineId)->first();
        $this->assertNotNull($line);
        $this->assertSame($startId, (int) $line->greige_production_start_id);
        $this->assertSame($prepared['line1_id'], (int) $line->purchase_order_line_id);
    }

    /**
     * 実績が指している発注明細の削除を、外部キーで拒否する。
     *
     * 入荷実績など、ほかの参照は作らない。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_deleting_referenced_purchase_order_line_is_rejected(): void
    {
        $prepared = $this->insertCommonPreparation();
        $startId = $this->insertStart($prepared['purchase_order_id']);
        $lineId = $this->insertStartLine($startId, $prepared['line1_id']);

        $this->assertRejected(function () use ($prepared): void {
            DB::table('purchase_order_lines')->where('id', $prepared['line1_id'])->delete();
        }, 'FOREIGN KEY constraint failed');

        $this->assertSame(1, DB::table('purchase_order_lines')->where('id', $prepared['line1_id'])->count());
        $line = DB::table('greige_production_start_lines')->where('id', $lineId)->first();
        $this->assertNotNull($line);
        $this->assertSame($prepared['line1_id'], (int) $line->purchase_order_line_id);
    }

    /**
     * 2表の索引が、列・列の順・主キー・重複禁止について設計と一致する。
     *
     * 索引の名前は合否に使わない。行の保存はしない。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_indexes_match_design(): void
    {
        $this->assertTableIndexes('greige_production_starts', [
            ['columns' => ['id'], 'unique' => true, 'primary' => true],
            ['columns' => ['request_id'], 'unique' => true, 'primary' => false],
            ['columns' => ['purchase_order_id'], 'unique' => false, 'primary' => false],
        ]);
        $this->assertTableIndexes('greige_production_start_lines', [
            ['columns' => ['id'], 'unique' => true, 'primary' => true],
            ['columns' => ['greige_production_start_id', 'purchase_order_line_id'], 'unique' => true, 'primary' => false],
            ['columns' => ['purchase_order_line_id'], 'unique' => false, 'primary' => false],
        ]);
    }

    /**
     * この変更は、設計で持たないと決めた列や表を追加しない。
     *
     * 列の一覧と、マイグレーション（表の構造を作る定義）の読み合わせで確認する。
     *
     * @return void PHPUnit が成功／失敗を判定するため戻り値は使わない
     */
    public function test_migration_does_not_add_excluded_tables_or_columns(): void
    {
        $this->assertSame(
            ['id', 'request_id', 'purchase_order_id', 'created_at', 'updated_at'],
            Schema::getColumnListing('greige_production_starts')
        );
        $this->assertSame(
            ['id', 'greige_production_start_id', 'purchase_order_line_id', 'qty_tan', 'created_at', 'updated_at'],
            Schema::getColumnListing('greige_production_start_lines')
        );

        foreach (['greige_production_starts', 'greige_production_start_lines'] as $table) {
            $columns = Schema::getColumnListing($table);
            $this->assertNotContains('code', $columns);
            $this->assertNotContains('started_qty_tan', $columns);
            $this->assertNotContains('cumulative_started_qty_tan', $columns);
            $this->assertNotContains('current_stock_kg', $columns);
            $this->assertNotContains('yarn_allocation_id', $columns);
        }

        $source = file_get_contents(database_path(
            'migrations/2026_12_13_000001_create_greige_production_start_tables.php'
        ));
        $this->assertNotFalse($source);

        preg_match_all("/Schema::create\\('([^']+)'/", $source, $created);
        $this->assertSame(
            ['greige_production_starts', 'greige_production_start_lines'],
            $created[1]
        );
        $this->assertStringNotContainsString('yarn_stock_movements', $source);
        $this->assertStringNotContainsString('Schema::table', $source);
        $this->assertStringContainsString("string('request_id', 36)", $source);
        $this->assertStringContainsString("decimal('qty_tan', 8, 2)", $source);
        $this->assertStringContainsString('$table->id()', $source);
        $this->assertStringContainsString('restrictOnDelete', $source);
        $this->assertStringNotContainsString('cascadeOnDelete', $source);
        $this->assertStringNotContainsString('nullOnDelete', $source);
    }

    /**
     * 加工先と納品先を1件ずつ入れ、その id を返す。
     *
     * 発注の必須参照を満たすためだけに置く。
     *
     * @return array{supplier_id: int, ship_to_id: int} 加工先と納品先の id
     */
    private function insertSupplierAndShipTo(): array
    {
        $supplierId = (int) DB::table('suppliers')->insertGetId([
            'name' => 'テスト加工場',
            'type' => 'weaving',
        ]);
        $shipToId = (int) DB::table('ship_tos')->insertGetId([
            'name' => 'テスト納品先',
            'type' => 'warehouse',
        ]);

        return [
            'supplier_id' => $supplierId,
            'ship_to_id' => $shipToId,
        ];
    }

    /**
     * 生機発注を1件入れ、その id を返す。
     *
     * 指定が無ければ `PO-S1-001` を使う。加工先と納品先がまだ無ければ先に作る。
     *
     * @param  string  $code  発注コード
     * @param  int|null  $supplierId  既存の加工先。未指定なら新しく作る
     * @param  int|null  $shipToId  既存の納品先。未指定なら新しく作る
     * @return int  発注の id
     */
    private function insertPurchaseOrder(string $code = 'PO-S1-001', ?int $supplierId = null, ?int $shipToId = null): int
    {
        if ($supplierId === null || $shipToId === null) {
            $parents = $this->insertSupplierAndShipTo();
            $supplierId ??= $parents['supplier_id'];
            $shipToId ??= $parents['ship_to_id'];
        }

        return (int) DB::table('purchase_orders')->insertGetId([
            'code' => $code,
            'type' => 'greige',
            'status' => 'ordered',
            'supplier_id' => $supplierId,
            'ship_to_id' => $shipToId,
            'order_date' => '2026-12-01',
            'due_date' => '2026-12-20',
        ]);
    }

    /**
     * 発注明細を1件入れ、その id を返す。
     *
     * 品目や数量など、空でよい列は入れない。
     *
     * @param  int  $purchaseOrderId  親の発注 id
     * @param  int  $lineNo  行番号
     * @return int  発注明細の id
     */
    private function insertPurchaseOrderLine(int $purchaseOrderId, int $lineNo): int
    {
        return (int) DB::table('purchase_order_lines')->insertGetId([
            'purchase_order_id' => $purchaseOrderId,
            'line_no' => $lineNo,
        ]);
    }

    /**
     * 仕様の共通準備（発注1件と明細2件）を入れ、その id を返す。
     *
     * @return array{purchase_order_id: int, line1_id: int, line2_id: int} 発注と明細の id
     */
    private function insertCommonPreparation(): array
    {
        $purchaseOrderId = $this->insertPurchaseOrder();

        return [
            'purchase_order_id' => $purchaseOrderId,
            'line1_id' => $this->insertPurchaseOrderLine($purchaseOrderId, 1),
            'line2_id' => $this->insertPurchaseOrderLine($purchaseOrderId, 2),
        ];
    }

    /**
     * 正しい開始登録を1件入れ、その id を返す。
     *
     * 日時は自動では入れず、空にする。
     *
     * @param  int  $purchaseOrderId  対象発注の id
     * @param  string  $requestId  登録操作の印
     * @return int  開始登録の id
     */
    private function insertStart(int $purchaseOrderId, string $requestId = self::REQUEST_ID): int
    {
        return (int) DB::table('greige_production_starts')->insertGetId([
            'request_id' => $requestId,
            'purchase_order_id' => $purchaseOrderId,
            'created_at' => null,
            'updated_at' => null,
        ]);
    }

    /**
     * 正しい開始実績を1件入れ、その id を返す。
     *
     * 日時は自動では入れず、空にする。
     *
     * @param  int  $startId  開始登録の id
     * @param  int  $purchaseOrderLineId  発注明細の id
     * @param  string  $qtyTan  今回開始反数
     * @return int  開始実績の id
     */
    private function insertStartLine(int $startId, int $purchaseOrderLineId, string $qtyTan = self::QTY_TAN): int
    {
        return (int) DB::table('greige_production_start_lines')->insertGetId([
            'greige_production_start_id' => $startId,
            'purchase_order_line_id' => $purchaseOrderLineId,
            'qty_tan' => $qtyTan,
            'created_at' => null,
            'updated_at' => null,
        ]);
    }

    /**
     * 指定した列が、必須か空を許すかが期待どおりであることを確認する。
     *
     * @param  string  $table  表名
     * @param  array<string, bool>  $expectedNullable  列名 => 空を許すなら true
     * @return void 合否は PHPUnit のアサーションで判定する
     */
    private function assertColumnsNullable(string $table, array $expectedNullable): void
    {
        $columns = [];
        foreach (Schema::getColumns($table) as $column) {
            $columns[$column['name']] = $column['nullable'];
        }

        foreach ($expectedNullable as $name => $nullable) {
            $this->assertArrayHasKey($name, $columns);
            $this->assertSame($nullable, $columns[$name], "{$table}.{$name} の空許可が期待と違う");
        }
    }

    /**
     * 主キーが id だけであることを確認する。
     *
     * @param  string  $table  表名
     * @return void 合否は PHPUnit のアサーションで判定する
     */
    private function assertPrimaryKeyIsId(string $table): void
    {
        $primary = null;
        foreach (Schema::getIndexes($table) as $index) {
            if ($index['primary'] === true) {
                $primary = $index;
                break;
            }
        }

        $this->assertNotNull($primary, "{$table} に主キーが無い");
        $this->assertSame(['id'], $primary['columns']);
    }

    /**
     * 表の索引が、列・列の順・重複禁止・主キーについて期待と一致することを確認する。
     *
     * 同じ列の組に索引が2本ないことも見る。索引の名前は見ない。
     *
     * @param  string  $table  表名
     * @param  list<array{columns: list<string>, unique: bool, primary: bool}>  $expected  期待する索引
     * @return void 合否は PHPUnit のアサーションで判定する
     */
    private function assertTableIndexes(string $table, array $expected): void
    {
        $actual = [];
        $columnSets = [];
        foreach (Schema::getIndexes($table) as $index) {
            $columnKey = implode(',', $index['columns']);
            $columnSets[$columnKey][] = $index;
            $actual[] = [
                'columns' => $index['columns'],
                'unique' => (bool) $index['unique'],
                'primary' => (bool) $index['primary'],
            ];
        }

        foreach ($columnSets as $columnKey => $indexes) {
            $this->assertCount(1, $indexes, "{$table} の列 {$columnKey} に索引が2本ある");
        }

        $this->assertEqualsCanonicalizing($expected, $actual);
    }

    /**
     * 保存または削除が、指定した制約の語句を含む例外で拒否されることを確認する。
     *
     * 例外が出ない場合は、その操作を不合格にする。
     *
     * @param  callable(): void  $operation  拒否される操作
     * @param  string  $constraintMessage  例外メッセージに含まれる語句
     * @return void 合否は PHPUnit のアサーションで判定する
     */
    private function assertRejected(callable $operation, string $constraintMessage): void
    {
        try {
            $operation();
            $this->fail('保存または削除が拒否されなかった');
        } catch (QueryException $exception) {
            $this->assertStringContainsString($constraintMessage, $exception->getMessage());
        }
    }
}
