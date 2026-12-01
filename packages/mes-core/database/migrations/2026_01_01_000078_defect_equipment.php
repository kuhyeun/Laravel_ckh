<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// 불량 설비 ( 12-01 · 품질관리 > 설비별불량분석 6009 )
//   defect.equipment_idx · equipment_src ( RUN 실적 · MANUAL 검사에서 고름 · AUTO 추정 · NULL 미지정 ) — 공정 불량만 ( Quality/Services/DefectEquipment )
//   있던 공정 불량은 같은 규칙( 실적 → 검사 시각의 실적 → 배정 설비 하나 )으로 한 번 채운다
//   메뉴 6009 「설비별불량분석」에 화면을 붙인다 ( Quality/EquipmentDefect · 조회만 )
return new class extends Migration {

    public function up(): void {
        if (Schema::hasTable('defect') && !Schema::hasColumn('defect', 'equipment_idx')) {
            Schema::table('defect', function (Blueprint $table) {
                $table->unsignedBigInteger('equipment_idx')->nullable()->after('run_idx')->comment('불량이 난 설비 ( 공정 불량 )');
                $table->enum('equipment_src', ['RUN', 'MANUAL', 'AUTO'])->nullable()->after('equipment_idx')->comment('설비 근거 ( 실적 · 검사에서 고름 · 추정 · NULL 미지정 )');
                $table->index(['equipment_idx', 'occurred_at']);
            });
            $svc = app(\MesCore\Quality\Services\DefectEquipment::class);
            foreach (DB::table('defect')->where('insp_type', 'PROCESS')->whereNull('equipment_idx')->get(['defect_idx', 'work_order_op_idx', 'run_idx', 'occurred_at']) as $d) {
                [$eq, $src] = $svc->resolve($d->work_order_op_idx ? (int) $d->work_order_op_idx : null, $d->run_idx ? (int) $d->run_idx : null, $d->occurred_at);
                if ($eq) DB::table('defect')->where('defect_idx', $d->defect_idx)->update(['equipment_idx' => $eq, 'equipment_src' => $src]);
            }
        }

        if (Schema::hasTable('system_menu')) {
            DB::table('system_menu')->where('menu_code', '6009')->whereNull('page_component')->update([
                'url_path' => '/quality/equipment-defect', 'page_component' => 'Quality/EquipmentDefect', 'read_only' => 'Y',
            ]);
            app(\MesCore\Menu\Services\MenuPermissionService::class)->bumpVersion();
        }
    }

    public function down(): void {
        if (Schema::hasTable('system_menu')) {
            DB::table('system_menu')->where('menu_code', '6009')->where('page_component', 'Quality/EquipmentDefect')->update(['url_path' => null, 'page_component' => null, 'read_only' => 'N']);
            app(\MesCore\Menu\Services\MenuPermissionService::class)->bumpVersion();
        }
        if (Schema::hasTable('defect') && Schema::hasColumn('defect', 'equipment_idx')) {
            Schema::table('defect', function (Blueprint $table) {
                $table->dropIndex(['equipment_idx', 'occurred_at']);
                $table->dropColumn(['equipment_idx', 'equipment_src']);
            });
        }
    }
};
