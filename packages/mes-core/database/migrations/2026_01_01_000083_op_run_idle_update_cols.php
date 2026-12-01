<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// 유휴 고치기 ( 12-01 ) — 수정자 · 수정일
return new class extends Migration {

    public function up(): void {
        if (Schema::hasTable('work_order_op_run_idle') && !Schema::hasColumn('work_order_op_run_idle', 'update_account_idx')) {
            Schema::table('work_order_op_run_idle', function (Blueprint $table) {
                $table->integer('update_account_idx')->nullable()->comment('수정자');
                $table->timestamp('update_datetime')->nullable()->comment('수정일');
            });
        }
    }

    public function down(): void {
        if (Schema::hasColumn('work_order_op_run_idle', 'update_account_idx')) {
            Schema::table('work_order_op_run_idle', fn (Blueprint $table) => $table->dropColumn(['update_account_idx', 'update_datetime']));
        }
    }
};
