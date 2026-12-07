<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// 진행 중 작업의 [유휴 시작] / [유휴 중지] ( 12-04 )
//   work_order_op_session.idle_started_at : 지금 유휴 중이면 그 시작 시각 ( 중지하면 비움 )
//   work_order_op_run_idle.session_idx    : 진행 중에 넣은 유휴 — 실적이 아직 없어 run_idx 는 비어 있다
//     [작업 종료] 로 실적이 생기면 run_idx 를 채운다 ( 작업 시작 취소면 같이 지운다 )
return new class extends Migration {

    public function up(): void {
        if (!Schema::hasColumn('work_order_op_session', 'idle_started_at')) {
            Schema::table('work_order_op_session', function (Blueprint $table) {
                $table->dateTime('idle_started_at')->nullable()->after('started_at')->comment('유휴 중이면 그 시작 시각');
            });
        }
        if (!Schema::hasColumn('work_order_op_run_idle', 'session_idx')) {
            Schema::table('work_order_op_run_idle', function (Blueprint $table) {
                $table->unsignedBigInteger('run_idx')->nullable()->comment('실적 ( 진행 중에 넣은 유휴는 종료 전까지 비어 있음 )')->change();
                $table->unsignedBigInteger('session_idx')->nullable()->after('run_idx')->comment('진행 중 작업에서 넣은 유휴');
                $table->index('session_idx');
            });
        }
    }

    public function down(): void {
        if (Schema::hasColumn('work_order_op_run_idle', 'session_idx')) {
            Schema::table('work_order_op_run_idle', function (Blueprint $table) {
                $table->dropIndex(['session_idx']);
                $table->dropColumn('session_idx');
            });
        }
        if (Schema::hasColumn('work_order_op_session', 'idle_started_at')) {
            Schema::table('work_order_op_session', function (Blueprint $table) {
                $table->dropColumn('idle_started_at');
            });
        }
    }
};
