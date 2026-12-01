<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// 계측기 관리 ( 12-01 · 설비관리 > 계측기 관리 9002 — Equip/GaugeManage )
//   gauge       : 계측기 ( 관리번호 GA-0001 · 점검 주기 개월 — 다음 점검일 = 마지막 점검일( 없으면 구입일 ) + 주기 )
//   gauge_check : 점검 이력 — 한 줄씩 쌓는다 ( 고치지 않고 지우고 다시 )
//   삭제 = 미사용 ( 이력은 남긴다 )
return new class extends Migration {

    public function up(): void {
        if (!Schema::hasTable('gauge')) {
            Schema::create('gauge', function (Blueprint $table) {
                $table->id('gauge_idx')->comment('계측기 IDX');
                $table->string('gauge_no', 40)->comment('관리번호 ( 유일 · 비우면 GA-0001 )');
                $table->string('gauge_name', 100)->comment('계측기명');
                $table->string('model', 100)->nullable()->comment('규격 · 모델');
                $table->string('maker', 100)->nullable()->comment('제조사');
                $table->string('serial_no', 100)->nullable()->comment('시리얼번호');
                $table->string('measure_range', 100)->nullable()->comment('측정 범위');
                $table->string('accuracy', 50)->nullable()->comment('정밀도');
                $table->string('location', 100)->nullable()->comment('사용 위치');
                $table->unsignedBigInteger('equipment_idx')->nullable()->comment('사용 설비');
                $table->integer('manager_idx')->nullable()->comment('담당자 ( account_member )');
                $table->date('purchase_date')->nullable()->comment('구입일');
                $table->unsignedSmallInteger('check_cycle_month')->nullable()->comment('점검 주기 ( 개월 · 비우면 주기 없음 )');
                $table->enum('is_use', ['Y', 'N'])->default('Y')->comment('사용 여부');
                $table->string('remark', 500)->nullable()->comment('비고');
                $table->integer('create_account_idx')->comment('등록자');
                $table->timestamp('create_datetime')->useCurrent()->comment('등록일');
                $table->integer('update_account_idx')->nullable()->comment('수정자');
                $table->timestamp('update_datetime')->nullable()->useCurrentOnUpdate()->comment('수정일');

                $table->unique('gauge_no');
                $table->index('is_use');
                $table->comment('계측기');
            });
        }

        if (!Schema::hasTable('gauge_check')) {
            Schema::create('gauge_check', function (Blueprint $table) {
                $table->id('gauge_check_idx')->comment('점검 이력 IDX');
                $table->unsignedBigInteger('gauge_idx')->comment('계측기');
                $table->date('check_date')->comment('점검일');
                $table->enum('check_type', ['REGULAR', 'CALIBRATION', 'REPAIR', 'ETC'])->default('REGULAR')->comment('구분 ( 정기점검 · 교정 · 수리 · 기타 )');
                $table->enum('result', ['PASS', 'FAIL', 'ADJUSTED'])->default('PASS')->comment('결과 ( 합격 · 불합격 · 조정 후 사용 )');
                $table->string('checker', 100)->nullable()->comment('점검자 · 기관');
                $table->string('content', 500)->nullable()->comment('내용');
                $table->integer('create_account_idx')->comment('등록자');
                $table->timestamp('create_datetime')->useCurrent()->comment('등록일');

                $table->index(['gauge_idx', 'check_date']);
                $table->foreign('gauge_idx')->references('gauge_idx')->on('gauge')->cascadeOnDelete();
                $table->comment('계측기 점검 이력');
            });
        }

        if (Schema::hasTable('system_menu')) {
            DB::table('system_menu')->where('menu_code', '9002')->whereNull('page_component')->update([
                'url_path' => '/equip/gauge', 'page_component' => 'Equip/GaugeManage',
            ]);
            app(\MesCore\Menu\Services\MenuPermissionService::class)->bumpVersion();
        }
    }

    public function down(): void {
        if (Schema::hasTable('system_menu')) {
            DB::table('system_menu')->where('menu_code', '9002')->where('page_component', 'Equip/GaugeManage')->update(['url_path' => null, 'page_component' => null]);
            app(\MesCore\Menu\Services\MenuPermissionService::class)->bumpVersion();
        }
        Schema::dropIfExists('gauge_check');
        Schema::dropIfExists('gauge');
    }
};
