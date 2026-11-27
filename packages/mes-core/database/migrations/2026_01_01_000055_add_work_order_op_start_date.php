<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// 공정 시작 기한 ( 11-27 ) — 작업지시 공정마다 계획 기간( 시작 ~ 기한 )을 한 번에 고른다 ( 날짜 범위 선택 )
//   비어 있으면 전처럼 기한만 ( 일정 간트는 앞 공정 기한부터로 본다 )
return new class extends Migration {

    public function up(): void {
        if (Schema::hasTable('work_order_op') && !Schema::hasColumn('work_order_op', 'start_date')) {
            Schema::table('work_order_op', function (Blueprint $table) {
                $table->date('start_date')->nullable()->after('cycle_time_sec')->comment('공정 시작 기한 ( 계획 — 비우면 앞 공정 기한부터 )');
            });
        }
    }

    public function down(): void {
        if (Schema::hasColumn('work_order_op', 'start_date')) {
            Schema::table('work_order_op', fn (Blueprint $table) => $table->dropColumn('start_date'));
        }
    }
};
