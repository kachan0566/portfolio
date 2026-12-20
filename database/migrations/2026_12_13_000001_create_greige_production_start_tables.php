<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 生機の生産開始登録1回と、明細ごとの開始実績を残す2表を作る。
 *
 * 登録の表を先に作り、実績の表がその id を指す。取り消すときは実績を先に消す。
 * 索引は外部キーより先に付ける。同じ列に索引が2本付かないようにするためである。
 */
return new class extends Migration
{
    /**
     * 登録の表を作り、続けて実績の表を作る。
     *
     * @return void 表を作るだけで、値は返さない
     */
    public function up(): void
    {
        Schema::create('greige_production_starts', function (Blueprint $table) {
            $table->id();
            $table->string('request_id', 36);
            $table->unsignedBigInteger('purchase_order_id');
            $table->timestamps();

            $table->unique('request_id');
            $table->index('purchase_order_id');
            $table->foreign('purchase_order_id')
                ->references('id')
                ->on('purchase_orders')
                ->restrictOnDelete();
        });

        Schema::create('greige_production_start_lines', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('greige_production_start_id');
            $table->unsignedBigInteger('purchase_order_line_id');
            $table->decimal('qty_tan', 8, 2);
            $table->timestamps();

            $table->unique(
                ['greige_production_start_id', 'purchase_order_line_id'],
                'greige_start_lines_start_po_line_unique'
            );
            $table->index('purchase_order_line_id');
            $table->foreign('greige_production_start_id')
                ->references('id')
                ->on('greige_production_starts')
                ->restrictOnDelete();
            $table->foreign('purchase_order_line_id')
                ->references('id')
                ->on('purchase_order_lines')
                ->restrictOnDelete();
        });
    }

    /**
     * 実績の表を消してから、登録の表を消す。
     *
     * 実績が登録の id を指しているため、親を先に消すと参照の約束が残って失敗する。
     *
     * @return void 表を消すだけで、値は返さない
     */
    public function down(): void
    {
        Schema::dropIfExists('greige_production_start_lines');
        Schema::dropIfExists('greige_production_starts');
    }
};
