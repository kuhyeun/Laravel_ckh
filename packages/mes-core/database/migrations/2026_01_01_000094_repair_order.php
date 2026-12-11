<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// 현물수정 수주 ( 12-09 · 수주관리 > 현물수정관리 2005 ) — 출하한 품목이 수정하러 돌아온 것
//   수주와 같은 표를 쓴다 ( 작업지시 · 출하 · 명세서가 그대로 이어지게 ) · 구분( order_type )만 더한다
//   ( 12-09 재설계 3단계 — 원래 출하 줄 연결 origin_shipment_line_idx 는 뺐다 · 품목 · 고객사를 직접 넣는다 )
//   메뉴 권한은 수주관리( 2001 )를 그대로 복사한다 — 새 설치는 config/menus.php
return new class extends Migration {

    private const CODE = 2005;
    private const PAGE = 'Order/RepairOrderManage';

    public function up(): void {
        if (!Schema::hasColumn('sales_order', 'order_type')) {
            Schema::table('sales_order', function (Blueprint $table) {
                $table->enum('order_type', ['NORMAL', 'REPAIR'])->default('NORMAL')->after('order_no')->comment('구분 ( NORMAL 일반 / REPAIR 현물수정 )');
                $table->index('order_type');
            });
        }
        $this->addMenu();
    }

    private function addMenu(): void {
        if (!Schema::hasTable('system_menu') || DB::table('system_menu')->where('page_component', self::PAGE)->exists()) return;
        $base = DB::table('system_menu')->where('page_component', 'Order/SalesOrderManage')->first();
        if (!$base) return;   // 새 설치( 메뉴가 아직 없음 ) · 수주 모듈이 없는 설치

        $code = self::CODE;
        while (DB::table('system_menu')->where('menu_code', (string) $code)->exists()) $code++;

        DB::transaction(function () use ($base, $code) {
            $siblings = DB::table('system_menu')->where('parent_menu_code', $base->parent_menu_code)->pluck('menu_idx');
            $idx = DB::table('system_menu')->insertGetId([
                'menu_code' => (string) $code, 'menu_name' => '현물수정관리', 'url_path' => '/order/repair', 'page_component' => self::PAGE,
                'page_options' => null, 'read_only' => 'N', 'create_account_idx' => 0, 'create_datetime' => now(), 'update_account_idx' => null, 'update_datetime' => null,
            ] + array_diff_key((array) $base, ['menu_idx' => 1]));

            foreach (['system_menu_option', 'permission_template_menu', 'account_menu_permission'] as $table) {
                $pk = DB::selectOne("SHOW KEYS FROM {$table} WHERE Key_name = 'PRIMARY'")->Column_name;
                foreach (DB::table($table)->where('menu_idx', $base->menu_idx)->get() as $r) {
                    $row = ['menu_idx' => $idx] + array_diff_key((array) $r, [$pk => 1]);
                    if ($table === 'system_menu_option') {   // 같은 묶음의 맨 뒤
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
            DB::table('system_menu')->where('page_component', self::PAGE)->delete();
            app(\MesCore\Menu\Services\MenuPermissionService::class)->bumpVersion();
        }
        Schema::table('sales_order', fn (Blueprint $table) => $table->dropColumn('order_type'));
    }
};
