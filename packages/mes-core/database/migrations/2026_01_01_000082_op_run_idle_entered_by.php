<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// 유휴 입력자 ( 12-01 ) — 유휴 입력 줄에서 고른 사람 ( 기본 = 로그인 계정 ) · 실제 저장한 계정은 create_account_idx 그대로
return new class extends Migration {

    public function up(): void {
        if (Schema::hasTable('work_order_op_run_idle') && !Schema::hasColumn('work_order_op_run_idle', 'entered_by')) {
            Schema::table('work_order_op_run_idle', function (Blueprint $table) {
                $table->integer('entered_by')->nullable()->after('remark')->comment('입력자 ( account_member · 고른 사람 )');
            });
            DB::table('work_order_op_run_idle')->whereNull('entered_by')->update(['entered_by' => DB::raw('create_account_idx')]);
        }
    }

    public function down(): void {
        if (Schema::hasColumn('work_order_op_run_idle', 'entered_by')) {
            Schema::table('work_order_op_run_idle', fn (Blueprint $table) => $table->dropColumn('entered_by'));
        }
    }
};
