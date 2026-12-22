<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// 전자결재 본체 ( 12-21 · Phase 2a — docs/전자결재-설계.md §5 · §6 )
//   1. 결재선 템플릿 approval_line · 단계 approval_line_stage · 결재자 approval_line_member
//   2. 전결 규정 approval_rule ( 문서 종류 + 금액 구간 → 결재선 )
//   3. 상신 문서 approval_doc ( 업무 문서 하나에 하나 · 재상신은 round + 1 ) · 회차별 단계 approval_stage · 결재자별 행위 approval_action
//   4. 켜고 끄기 정리 : feature.approval( 기능 스위치 ) → 시스템 설정 > 모듈 「Approval」 · shipment.approval → approval.shipment ( 문서별 )
//      feature.approval 이 켜져 있던 서버는 모듈을 켠다 · 출하 결재 값은 그대로 옮긴다
return new class extends Migration {

    public function up(): void {
        Schema::create('approval_line', function (Blueprint $table) {
            $table->id('approval_line_idx')->comment('결재선 IDX');
            $table->string('doc_type', 20)->comment('문서 종류 ( ApprovalService::DOC_TYPES — SHIPMENT … )');
            $table->string('line_name', 60)->comment('결재선 이름');
            $table->enum('is_default', ['Y', 'N'])->default('N')->comment('기본 결재선 ( 전결 규정이 안 맞을 때 · 종류마다 하나 )');
            $table->enum('is_use', ['Y', 'N'])->default('Y')->comment('사용');
            $table->integer('create_account_idx')->comment('등록자');
            $table->timestamp('create_datetime')->useCurrent()->comment('등록일');
            $table->integer('update_account_idx')->nullable()->comment('수정자');
            $table->timestamp('update_datetime')->nullable()->useCurrentOnUpdate()->comment('수정일');
            $table->index(['doc_type', 'is_use']);
            $table->comment('결재선 템플릿 ( 업체가 등록 )');
        });

        Schema::create('approval_line_stage', function (Blueprint $table) {
            $table->unsignedBigInteger('approval_line_idx')->comment('결재선 IDX');
            $table->unsignedSmallInteger('seq')->comment('단계 순서 ( 1부터 )');
            $table->enum('step_type', ['APPROVAL', 'AGREEMENT', 'REFERENCE'])->comment('결재 · 합의 · 참조');
            $table->enum('parallel_rule', ['ALL', 'ANY'])->default('ALL')->comment('여러 명일 때 ALL 전원 · ANY 한 명');
            $table->primary(['approval_line_idx', 'seq']);
            $table->comment('결재선 단계');
        });

        Schema::create('approval_line_member', function (Blueprint $table) {
            $table->unsignedBigInteger('approval_line_idx')->comment('결재선 IDX');
            $table->unsignedSmallInteger('seq')->comment('단계 순서');
            $table->integer('account_idx')->comment('결재자 ( account_member )');
            $table->enum('can_final', ['Y', 'N'])->default('N')->comment('전결 권한');
            $table->primary(['approval_line_idx', 'seq', 'account_idx']);
            $table->comment('결재선 단계별 결재자 ( 병렬이면 여러 행 )');
        });

        Schema::create('approval_rule', function (Blueprint $table) {
            $table->id('approval_rule_idx')->comment('전결 규정 IDX');
            $table->string('doc_type', 20)->comment('문서 종류');
            $table->decimal('amount_min', 18, 2)->nullable()->comment('금액 하한 ( 이상 · NULL = 없음 )');
            $table->decimal('amount_max', 18, 2)->nullable()->comment('금액 상한 ( 이하 · NULL = 없음 )');
            $table->unsignedBigInteger('approval_line_idx')->comment('적용할 결재선');
            $table->unsignedSmallInteger('priority')->default(1)->comment('평가 순서 ( 낮을수록 먼저 )');
            $table->enum('is_use', ['Y', 'N'])->default('Y')->comment('사용');
            $table->integer('create_account_idx')->comment('등록자');
            $table->timestamp('create_datetime')->useCurrent()->comment('등록일');
            $table->integer('update_account_idx')->nullable()->comment('수정자');
            $table->timestamp('update_datetime')->nullable()->useCurrentOnUpdate()->comment('수정일');
            $table->index(['doc_type', 'is_use', 'priority']);
            $table->comment('전결 규정 ( 문서 종류 + 금액 구간 → 결재선 · 부서 조건은 보류 )');
        });

        Schema::create('approval_doc', function (Blueprint $table) {
            $table->id('approval_doc_idx')->comment('결재 문서 IDX');
            $table->string('doc_type', 20)->comment('문서 종류');
            $table->unsignedBigInteger('ref_idx')->comment('원본 IDX ( shipment_idx … )');
            $table->string('doc_no', 30)->comment('원본 문서 번호');
            $table->string('title', 120)->comment('제목');
            $table->json('body')->nullable()->comment('고정 항목 ( 상신할 때 값 — [[항목, 값]] · 줄 )');
            $table->decimal('amount', 18, 2)->nullable()->comment('금액 ( 전결 규정 매칭 · 없으면 NULL )');
            $table->unsignedBigInteger('approval_line_idx')->comment('적용된 결재선');
            $table->unsignedBigInteger('approval_rule_idx')->nullable()->comment('맞은 전결 규정 ( NULL = 기본 결재선 )');
            $table->unsignedSmallInteger('round')->default(1)->comment('회차 ( 재상신마다 + 1 )');
            $table->unsignedSmallInteger('current_seq')->nullable()->comment('지금 열린 단계 ( 끝나면 NULL )');
            $table->enum('status', ['PENDING', 'APPROVED', 'REJECTED', 'CANCELED'])->comment('진행 · 승인 · 반려 · 회수 / 취소');
            $table->string('draft_comment', 500)->nullable()->comment('상신 의견 ( 이번 회차 )');
            $table->integer('drafted_by')->comment('상신자');
            $table->dateTime('drafted_at')->comment('상신 일시 ( 이번 회차 )');
            $table->integer('final_by')->nullable()->comment('전결로 종결한 사람');
            $table->dateTime('closed_at')->nullable()->comment('종결 일시');
            $table->string('reject_reason', 500)->nullable()->comment('반려 사유');
            $table->unique(['doc_type', 'ref_idx']);
            $table->index(['status', 'drafted_at']);
            $table->index(['drafted_by', 'status']);
            $table->comment('상신된 결재 문서 ( 업무 문서 하나에 하나 )');
        });

        Schema::create('approval_stage', function (Blueprint $table) {
            $table->unsignedBigInteger('approval_doc_idx')->comment('결재 문서 IDX');
            $table->unsignedSmallInteger('round')->comment('회차');
            $table->unsignedSmallInteger('seq')->comment('단계 순서');
            $table->enum('step_type', ['APPROVAL', 'AGREEMENT', 'REFERENCE'])->comment('결재 · 합의 · 참조 ( 복사 )');
            $table->enum('parallel_rule', ['ALL', 'ANY'])->comment('ALL · ANY ( 복사 )');
            $table->enum('status', ['WAITING', 'DONE', 'REJECTED', 'SKIPPED'])->default('WAITING')->comment('단계 상태');
            $table->primary(['approval_doc_idx', 'round', 'seq']);
            $table->comment('결재 문서의 단계 ( 회차별 · 상신할 때 결재선을 복사 )');
        });

        Schema::create('approval_action', function (Blueprint $table) {
            $table->unsignedBigInteger('approval_doc_idx')->comment('결재 문서 IDX');
            $table->unsignedSmallInteger('round')->comment('회차');
            $table->unsignedSmallInteger('seq')->comment('단계 순서');
            $table->integer('account_idx')->comment('결재자');
            $table->enum('can_final', ['Y', 'N'])->default('N')->comment('전결 권한 ( 복사 )');
            $table->enum('status', ['WAITING', 'APPROVED', 'AGREED', 'REJECTED', 'SKIPPED', 'NOTIFIED'])->default('WAITING')->comment('행위');
            $table->enum('is_final', ['Y', 'N'])->default('N')->comment('전결로 승인');
            $table->dateTime('acted_at')->nullable()->comment('처리 일시');
            $table->string('comment', 500)->nullable()->comment('의견 · 반려 사유');
            $table->primary(['approval_doc_idx', 'round', 'seq', 'account_idx']);
            $table->index(['account_idx', 'status']);
            $table->comment('결재자별 행위 ( 회차별 )');
        });

        $this->moveSwitches();
    }

    // feature.approval → 모듈 · shipment.approval → approval.shipment
    private function moveSwitches(): void {
        if (!Schema::hasTable('system_config')) {
            return;
        }
        $feature = DB::table('system_config')->where('system_config_group_key', 'feature')->where('system_config_key', 'approval')->first();
        $ship    = DB::table('system_config')->where('system_config_group_key', 'shipment')->where('system_config_key', 'approval')->first();
        $featureOn = $feature && $feature->system_config_value === 'Y';

        if ($featureOn && Schema::hasTable('system_module')) {
            DB::table('system_module')->updateOrInsert(['module_code' => 'Approval'], ['is_use' => 'Y', 'update_datetime' => now()]);
        }
        if ($ship) {
            DB::table('system_config')->where('system_config_group_key', 'shipment')->where('system_config_key', 'approval')->update([
                'system_config_group_key'        => 'approval',
                'system_config_key'              => 'shipment',
                'system_config_value'            => $featureOn && $ship->system_config_value === 'Y' ? 'Y' : null,
                'system_config_depends_on_key'   => null,
                'system_config_depends_on_value' => null,
            ]);
        }
        if ($feature) {
            DB::table('system_config')->where('system_config_group_key', 'feature')->where('system_config_key', 'approval')->delete();
        }
        if (Schema::hasTable('system_config_history')) {
            DB::table('system_config_history')->where('system_config_group_key', 'shipment')->where('system_config_key', 'approval')
                ->update(['system_config_group_key' => 'approval', 'system_config_key' => 'shipment']);
        }
        app(\MesCore\Basic\Services\PolicyService::class)->flush();
    }

    public function down(): void {
        foreach (['approval_action', 'approval_stage', 'approval_doc', 'approval_rule', 'approval_line_member', 'approval_line_stage', 'approval_line'] as $t) {
            Schema::dropIfExists($t);
        }
        // 설정은 이름만 되돌린다 ( 값 · 기능 스위치는 시더가 다시 만든다 )
        DB::table('system_config')->where('system_config_group_key', 'approval')->where('system_config_key', 'shipment')->update([
            'system_config_group_key' => 'shipment', 'system_config_key' => 'approval',
            'system_config_depends_on_key' => 'feature.approval', 'system_config_depends_on_value' => 'Y',
        ]);
    }
};
