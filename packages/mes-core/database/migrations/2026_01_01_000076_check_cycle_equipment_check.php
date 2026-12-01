<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// 점검 기준 통일 + 설비 보전 ( 12-01 )
//   gauge : 점검 주기( 개월 ) → 설비관리와 같은 점검 기준 check_cycle( 미지정 · 주간 · 월간 · 연간 ) + 점검 기준날짜 check_base ( Support/CheckSchedule )
//           주기 개월은 연간( 12 ) · 월간( 1 )만 옮기고 나머지는 미지정 ( 이 마이그레이션 때 계측기 데이터 없음 )
//   equipment_check : 설비 점검 이력 ( 설비관리 > 설비보전관리 9001 — 설비 등록은 기준정보관리 · 여기서는 이력만 한 줄씩 )
//   메뉴 9001 「설비보전관리」에 화면을 붙인다 ( Equip/EquipmentCheck )
return new class extends Migration {

    public function up(): void {
        if (Schema::hasTable('gauge') && !Schema::hasColumn('gauge', 'check_cycle')) {
            Schema::table('gauge', function (Blueprint $table) {
                $table->enum('check_cycle', ['NONE', 'WEEKLY', 'MONTHLY', 'YEARLY'])->default('NONE')->after('purchase_date')->comment('점검 기준 ( 미지정 · 주간 · 월간 · 연간 )');
                $table->string('check_base', 10)->nullable()->after('check_cycle')->comment('점검 기준날짜 ( 주간 1 ~ 7 요일 · 월간 1 ~ 31 일 · 연간 YYYY-MM-DD )');
            });
            foreach (DB::table('gauge')->whereNotNull('check_cycle_month')->get(['gauge_idx', 'check_cycle_month', 'purchase_date']) as $g) {
                $base = $g->purchase_date ?? now()->toDateString();
                if ((int) $g->check_cycle_month === 12) DB::table('gauge')->where('gauge_idx', $g->gauge_idx)->update(['check_cycle' => 'YEARLY', 'check_base' => $base]);
                if ((int) $g->check_cycle_month === 1) DB::table('gauge')->where('gauge_idx', $g->gauge_idx)->update(['check_cycle' => 'MONTHLY', 'check_base' => (string) (int) substr($base, 8, 2)]);
            }
            Schema::table('gauge', fn (Blueprint $table) => $table->dropColumn('check_cycle_month'));
        }

        if (!Schema::hasTable('equipment_check')) {
            Schema::create('equipment_check', function (Blueprint $table) {
                $table->id('equipment_check_idx')->comment('설비 점검 이력 IDX');
                $table->unsignedBigInteger('equipment_idx')->comment('설비');
                $table->date('check_date')->comment('점검일');
                $table->enum('check_type', ['REGULAR', 'REPAIR', 'PART', 'ETC'])->default('REGULAR')->comment('구분 ( 정기점검 · 수리 · 부품 교체 · 기타 )');
                $table->enum('result', ['NORMAL', 'ABNORMAL', 'FIXED'])->default('NORMAL')->comment('결과 ( 정상 · 이상 · 조치 완료 )');
                $table->string('checker', 100)->nullable()->comment('점검자 · 업체');
                $table->string('content', 500)->nullable()->comment('내용');
                $table->integer('create_account_idx')->comment('등록자');
                $table->timestamp('create_datetime')->useCurrent()->comment('등록일');

                $table->index(['equipment_idx', 'check_date']);
                $table->foreign('equipment_idx')->references('equipment_idx')->on('equipment')->cascadeOnDelete();
                $table->comment('설비 점검 이력 ( 설비보전관리 )');
            });
        }

        if (Schema::hasTable('system_menu')) {
            DB::table('system_menu')->where('menu_code', '9001')->whereNull('page_component')->update([
                'url_path' => '/equip/maintenance', 'page_component' => 'Equip/EquipmentCheck',
            ]);
            app(\MesCore\Menu\Services\MenuPermissionService::class)->bumpVersion();
        }
    }

    public function down(): void {
        if (Schema::hasTable('system_menu')) {
            DB::table('system_menu')->where('menu_code', '9001')->where('page_component', 'Equip/EquipmentCheck')->update(['url_path' => null, 'page_component' => null]);
            app(\MesCore\Menu\Services\MenuPermissionService::class)->bumpVersion();
        }
        Schema::dropIfExists('equipment_check');
        if (Schema::hasTable('gauge') && Schema::hasColumn('gauge', 'check_cycle')) {
            Schema::table('gauge', function (Blueprint $table) {
                $table->unsignedSmallInteger('check_cycle_month')->nullable()->after('purchase_date')->comment('점검 주기 ( 개월 )');
            });
            DB::table('gauge')->where('check_cycle', 'YEARLY')->update(['check_cycle_month' => 12]);
            DB::table('gauge')->where('check_cycle', 'MONTHLY')->update(['check_cycle_month' => 1]);
            Schema::table('gauge', fn (Blueprint $table) => $table->dropColumn(['check_cycle', 'check_base']));
        }
    }
};
