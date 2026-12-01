<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// 공정 실적 시작 / 종료 · 유휴 ( 12-01 )
//   work_order_op_session : [작업 시작] 으로 생기는 진행 중 작업 ( 시스템 설정 production.op_run_start_stop ) — 재고 · 실적은 아무것도 안 남긴다
//     [작업 종료] = 실적 등록 창( 시작 시각 · 설비 · 작업자가 채워짐 ) → 저장하면 실적( run )이 생기고 이 행은 DONE · run_idx
//     같은 공정 · 같은 설비 · 같은 작업자로 두 번 시작은 막는다 ( 설비 · 작업자가 다르면 여러 개 동시에 )
//   work_order_op_run_idle : 실적의 유휴 ( 설정과 관계없이 ) — 실적 시작 ~ 종료 안 · 서로 겹치지 않게 · 소요 = ( 종료 − 시작 ) − 유휴 합
//   공통코드 IDLE_REASON : 유휴 사유
return new class extends Migration {

    private const REASONS = ['MATERIAL' => '자재 대기', 'BREAKDOWN' => '설비 고장', 'CHANGEOVER' => '금형 · 공구 교체', 'QUALITY' => '품질 확인', 'BREAK' => '휴식', 'ETC' => '기타'];

    public function up(): void {
        if (!Schema::hasTable('work_order_op_session')) {
            Schema::create('work_order_op_session', function (Blueprint $table) {
                $table->id('session_idx')->comment('진행 중 작업 IDX');
                $table->unsignedBigInteger('work_order_op_idx')->comment('지시 공정');
                $table->unsignedBigInteger('equipment_idx')->nullable()->comment('설비');
                $table->integer('operator_idx')->comment('작업자 ( account_member )');
                $table->dateTime('started_at')->comment('작업 시작');
                $table->enum('status', ['OPEN', 'DONE', 'CANCELED'])->default('OPEN')->comment('상태 ( 진행 중 · 종료 · 취소 )');
                $table->unsignedBigInteger('run_idx')->nullable()->comment('종료하며 만든 실적');
                $table->dateTime('ended_at')->nullable()->comment('종료 · 취소한 때');
                $table->integer('ended_by')->nullable()->comment('종료 · 취소한 사람');
                $table->integer('create_account_idx')->comment('시작한 계정');
                $table->timestamp('create_datetime')->useCurrent()->comment('등록일');
                $table->integer('update_account_idx')->nullable()->comment('수정자');
                $table->timestamp('update_datetime')->nullable()->useCurrentOnUpdate()->comment('수정일');

                $table->index(['work_order_op_idx', 'status']);
                $table->index(['operator_idx', 'status']);
                $table->foreign('work_order_op_idx')->references('work_order_op_idx')->on('work_order_op')->cascadeOnDelete();
                $table->comment('공정 진행 중 작업 ( 작업 시작 / 종료 )');
            });
        }

        if (!Schema::hasTable('work_order_op_run_idle')) {
            Schema::create('work_order_op_run_idle', function (Blueprint $table) {
                $table->id('idle_idx')->comment('유휴 IDX');
                $table->unsignedBigInteger('run_idx')->comment('실적');
                $table->dateTime('idle_from')->comment('유휴 시작');
                $table->dateTime('idle_to')->comment('유휴 끝');
                $table->string('reason_code', 30)->comment('사유 ( 공통코드 IDLE_REASON )');
                $table->string('remark', 200)->nullable()->comment('비고');
                $table->integer('create_account_idx')->comment('등록자');
                $table->timestamp('create_datetime')->useCurrent()->comment('등록일');

                $table->index(['run_idx', 'idle_from']);
                $table->foreign('run_idx')->references('run_idx')->on('work_order_op_run')->cascadeOnDelete();
                $table->comment('공정 실적 유휴 시간');
            });
        }

        if (Schema::hasTable('system_code_group') && !DB::table('system_code_group')->where('system_code_group_key', 'IDLE_REASON')->exists()) {
            DB::table('system_code_group')->insert(['system_code_group_key' => 'IDLE_REASON', 'system_code_group_name' => '유휴 사유',
                'system_code_group_desc' => '공정 실적의 유휴 시간 사유 ( 소요 시간에서 뺀다 )', 'create_account_idx' => 0]);
            $sort = 0;
            foreach (self::REASONS as $key => $name) {
                DB::table('system_code')->insertOrIgnore(['system_code_group_key' => 'IDLE_REASON', 'system_code_key' => $key, 'system_code_name' => $name,
                    'is_use' => 'Y', 'sort_order' => ++$sort, 'create_account_idx' => 0]);
            }
        }
    }

    public function down(): void {
        Schema::dropIfExists('work_order_op_run_idle');
        Schema::dropIfExists('work_order_op_session');
        if (Schema::hasTable('system_code_group')) {
            DB::table('system_code')->where('system_code_group_key', 'IDLE_REASON')->delete();
            DB::table('system_code_group')->where('system_code_group_key', 'IDLE_REASON')->delete();
        }
    }
};
