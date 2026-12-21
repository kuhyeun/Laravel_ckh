<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// 부적합품 재작업 ( 12-21 ) — 공정 불량을 불량 난 공정부터 다시 ( 자재 없이 · 원래 작업지시의 공정 중 고른 공정 ~ 끝 )
//   처리 방법에 REWORK · 어느 공정부터 다시 했는지 start_op_idx ( 원래 작업지시의 work_order_op_idx )
return new class extends Migration {

    public function up(): void {
        if (!Schema::hasTable('nonconform_action')) return;
        DB::statement("ALTER TABLE nonconform_action MODIFY action ENUM('SCRAP','REMAKE','REWORK','CLOSED') NOT NULL COMMENT 'SCRAP 폐기 / REMAKE 새로 생산 / REWORK 불량 공정부터 재작업 / CLOSED 기능 전의 불량'");
        if (!Schema::hasColumn('nonconform_action', 'start_op_idx')) {
            Schema::table('nonconform_action', function (Blueprint $table) {
                $table->unsignedBigInteger('start_op_idx')->nullable()->after('work_order_idx')->comment('재작업 시작 공정 ( 원래 작업지시의 work_order_op_idx )');
            });
        }
    }

    public function down(): void {
        if (!Schema::hasTable('nonconform_action')) return;
        if (Schema::hasColumn('nonconform_action', 'start_op_idx')) {
            Schema::table('nonconform_action', fn (Blueprint $table) => $table->dropColumn('start_op_idx'));
        }
        DB::table('nonconform_action')->where('action', 'REWORK')->update(['action' => 'REMAKE']);
        DB::statement("ALTER TABLE nonconform_action MODIFY action ENUM('SCRAP','REMAKE','CLOSED') NOT NULL COMMENT 'SCRAP 폐기 / REMAKE 새로 생산 / CLOSED 기능 전의 불량'");
    }
};
