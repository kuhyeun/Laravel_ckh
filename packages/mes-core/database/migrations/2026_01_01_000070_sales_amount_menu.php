<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// 수주금액관리 ( 2004 · 11-30 ) — 「( 미개발 )」 숨김 메뉴에 화면을 붙인다 ( 조회 전용 · Order/SalesAmount )
//   MenuSeeder 는 이미 있는 메뉴를 건드리지 않으므로 여기서 ( 새로 설치하는 곳은 menus.php 값 )
return new class extends Migration {

    public function up(): void {
        if (!Schema::hasTable('system_menu')) {
            return;
        }
        DB::table('system_menu')->where('menu_code', '2004')->whereNull('page_component')->update([
            'menu_name' => '수주금액관리', 'url_path' => '/order/amount', 'page_component' => 'Order/SalesAmount',
            'read_only' => 'Y', 'is_use' => 'Y', 'is_display' => 'Y',
        ]);
        app(\MesCore\Menu\Services\MenuPermissionService::class)->bumpVersion();
    }

    public function down(): void {
        if (!Schema::hasTable('system_menu')) {
            return;
        }
        DB::table('system_menu')->where('menu_code', '2004')->where('page_component', 'Order/SalesAmount')->update([
            'menu_name' => '수주금액관리 ( 미개발 )', 'url_path' => null, 'page_component' => null, 'read_only' => 'N', 'is_display' => 'N',
        ]);
        app(\MesCore\Menu\Services\MenuPermissionService::class)->bumpVersion();
    }
};
