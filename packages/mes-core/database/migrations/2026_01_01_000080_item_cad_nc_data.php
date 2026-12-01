<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// CAD DATA 관리 ( 11002 ) · NC DATA 관리 ( 11003 ) — 12-01 · 품목별 파일 올리기 ( 같은 화면 · 제목 · 데이터만 다르다 )
//   파일 = 공용 첨부 ( ref_type item_cad · item_nc · ref_idx = 품목 ) — 첨부 구분 ATTACH_TYPE 에 CAD · NC 추가
//   메뉴 이름의 「 ( 미개발 )」 을 떼고 보이게 · 화면 Document/CadDataManage · Document/NcDataManage
return new class extends Migration {

    private const MENUS = [
        '11002' => ['CAD DATA 관리', '/document/cad', 'Document/CadDataManage'],
        '11003' => ['NC DATA 관리', '/document/nc', 'Document/NcDataManage'],
    ];

    public function up(): void {
        if (Schema::hasTable('system_code')) {
            $sort = (int) DB::table('system_code')->where('system_code_group_key', 'ATTACH_TYPE')->max('sort_order');
            foreach (['CAD' => 'CAD DATA', 'NC' => 'NC DATA'] as $key => $name) {
                DB::table('system_code')->insertOrIgnore([
                    'system_code_group_key' => 'ATTACH_TYPE', 'system_code_key' => $key, 'system_code_name' => $name,
                    'is_use' => 'Y', 'sort_order' => ++$sort, 'create_account_idx' => 0,
                ]);
            }
        }
        if (Schema::hasTable('system_menu')) {
            foreach (self::MENUS as $code => [$name, $url, $page]) {
                DB::table('system_menu')->where('menu_code', $code)->whereNull('page_component')->update([
                    'menu_name' => $name, 'url_path' => $url, 'page_component' => $page, 'is_display' => 'Y', 'update_datetime' => now(),
                ]);
            }
            app(\MesCore\Menu\Services\MenuPermissionService::class)->bumpVersion();
        }
    }

    public function down(): void {
        if (Schema::hasTable('system_menu')) {
            foreach (self::MENUS as $code => [$name, $url, $page]) {
                DB::table('system_menu')->where('menu_code', $code)->where('page_component', $page)
                    ->update(['menu_name' => "{$name} ( 미개발 )", 'url_path' => null, 'page_component' => null, 'is_display' => 'N']);
            }
            app(\MesCore\Menu\Services\MenuPermissionService::class)->bumpVersion();
        }
    }
};
