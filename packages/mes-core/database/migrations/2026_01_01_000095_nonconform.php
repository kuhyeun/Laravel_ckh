<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// 부적합품 처리 ( 12-09 · 품질관리 6012 ) — 공정 · 출하 불량을 폐기 · 새로 생산으로 정한 기록 ( 현물수정은 12-09 재설계로 뺐다 — 현물수정관리에서 )
//   재생산으로 만든 생산계획 · 작업지시는 rework_action_idx 로 표시한다 → 수주의 계획 · 지시 수량 집계에서 뺀다
//   이 기능 전의 불량은 「처리 완료( 기존 )」 으로 닫는다 · 메뉴가 이미 있으면 그 메뉴에 화면을 잇고 없으면 불량유형분석 메뉴의 권한을 복사해 만든다
return new class extends Migration {

    private const CODE = 6012;
    private const PAGE = 'Quality/NonconformManage';
    private const URL  = '/quality/nonconform';

    public function up(): void {
        if (!Schema::hasTable('nonconform_action')) {
            // 외래키는 걸지 않는다 — 계획 · 지시가 이 표를, 이 표가 계획 · 지시를 서로 가리킨다
            Schema::create('nonconform_action', function (Blueprint $table) {
                $table->id('action_idx');
                $table->unsignedBigInteger('defect_idx')->index()->comment('불량');
                $table->enum('action', ['SCRAP', 'REMAKE', 'CLOSED'])->comment('SCRAP 폐기 / REMAKE 새로 생산 / CLOSED 기능 전의 불량');
                $table->decimal('qty', 18, 6)->comment('처리 수량');
                $table->unsignedBigInteger('production_plan_idx')->nullable()->index()->comment('만든 생산계획');
                $table->unsignedBigInteger('work_order_idx')->nullable()->index()->comment('만든 작업지시');
                $table->string('remark', 200)->nullable()->comment('사유');
                $table->char('is_canceled', 1)->default('N');
                $table->integer('create_account_idx')->default(0);
                $table->timestamp('create_datetime')->useCurrent();
                $table->integer('canceled_by')->nullable();
                $table->dateTime('canceled_at')->nullable();
                $table->comment('부적합품 처리');
            });
            DB::statement("INSERT INTO nonconform_action (defect_idx, action, qty, create_account_idx)
                SELECT d.defect_idx, 'CLOSED', d.qty, 0 FROM defect d LEFT JOIN inspection i ON i.inspection_idx = d.inspection_idx
                WHERE d.insp_type IN ('PROCESS','SUBCON','SHIPPING') AND d.is_canceled = 'N' AND COALESCE(i.insp_type, '') NOT LIKE 'IFL\\_%'");
        }
        foreach (['production_plan', 'work_order'] as $t) {
            if (!Schema::hasColumn($t, 'rework_action_idx')) {
                Schema::table($t, function (Blueprint $table) {
                    $table->unsignedBigInteger('rework_action_idx')->nullable()->index()->comment('부적합품 처리( 재생산 )');
                });
            }
        }
        $this->addMenu();
    }

    private function addMenu(): void {
        if (!Schema::hasTable('system_menu') || DB::table('system_menu')->where('page_component', self::PAGE)->exists()) return;
        $set  = ['menu_name' => '부적합품 처리', 'url_path' => self::URL, 'page_component' => self::PAGE, 'is_use' => 'Y', 'is_display' => 'Y'];
        $mine = DB::table('system_menu')->where('menu_name', 'like', '부적합품 처리%')->whereNull('page_component')->first();
        if ($mine) {
            DB::table('system_menu')->where('menu_idx', $mine->menu_idx)->update($set);
            app(\MesCore\Menu\Services\MenuPermissionService::class)->bumpVersion();
            return;
        }
        $base = DB::table('system_menu')->where('page_component', 'Quality/DefectHistory')->first();
        if (!$base) return;   // 새 설치( config/menus.php ) · 품질 모듈이 없는 설치
        $code = self::CODE;
        while (DB::table('system_menu')->where('menu_code', (string) $code)->exists()) $code++;
        DB::transaction(function () use ($base, $code, $set) {
            $siblings = DB::table('system_menu')->where('parent_menu_code', $base->parent_menu_code)->pluck('menu_idx');
            $idx = DB::table('system_menu')->insertGetId($set + [
                'menu_code' => (string) $code, 'page_options' => null, 'read_only' => 'N',
                'create_account_idx' => 0, 'create_datetime' => now(), 'update_account_idx' => null, 'update_datetime' => null,
            ] + array_diff_key((array) $base, ['menu_idx' => 1]));
            foreach (['system_menu_option', 'permission_template_menu', 'account_menu_permission'] as $table) {
                $pk = DB::selectOne("SHOW KEYS FROM {$table} WHERE Key_name = 'PRIMARY'")->Column_name;
                foreach (DB::table($table)->where('menu_idx', $base->menu_idx)->get() as $r) {
                    $row = ['menu_idx' => $idx] + array_diff_key((array) $r, [$pk => 1]);
                    if ($table === 'system_menu_option') {
                        $row['menu_sort'] = (int) DB::table($table)->whereIn('menu_idx', $siblings)->where('menu_level', $r->menu_level)->max('menu_sort') + 1;
                    }
                    DB::table($table)->insert($row);
                }
            }
        });
        app(\MesCore\Menu\Services\MenuPermissionService::class)->bumpVersion();
    }

    public function down(): void {
        if (Schema::hasTable('system_menu')) {
            DB::table('system_menu')->where('page_component', self::PAGE)->update(['menu_name' => '부적합품 처리 ( 미개발 )', 'url_path' => null, 'page_component' => null, 'is_display' => 'N']);
            app(\MesCore\Menu\Services\MenuPermissionService::class)->bumpVersion();
        }
        foreach (['production_plan', 'work_order'] as $t) {
            Schema::table($t, fn (Blueprint $table) => $table->dropColumn('rework_action_idx'));
        }
        Schema::dropIfExists('nonconform_action');
    }
};
