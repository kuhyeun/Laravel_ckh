<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// 검사불량이력 ( 12-01 · 품질관리 ) — 메뉴 넷이 한 화면( Quality/InspectionDefect )을 같이 쓴다 · 조회만
//   6005 검사불량이력 : 탭 전체 · 수입 · 공정 · 출하 ( page_options insp_type ALL )
//   6006 수입검사불량이력 · 6007 공정검사불량이력( 외주 품질검사 포함 ) · 6008 출하검사불량이력 : 그 검사로 고정
return new class extends Migration {

    private const MENUS = [
        '6005' => ['/quality/inspection-defect', 'ALL'],
        '6006' => ['/quality/incoming-defect', 'INCOMING'],
        '6007' => ['/quality/process-defect', 'PROCESS'],
        '6008' => ['/quality/shipping-defect', 'SHIPPING'],
    ];

    public function up(): void {
        if (!Schema::hasTable('system_menu')) return;
        foreach (self::MENUS as $code => [$url, $type]) {
            DB::table('system_menu')->where('menu_code', $code)->whereNull('page_component')->update([
                'url_path' => $url, 'page_component' => 'Quality/InspectionDefect', 'page_options' => json_encode(['insp_type' => $type]), 'read_only' => 'Y',
            ]);
        }
        app(\MesCore\Menu\Services\MenuPermissionService::class)->bumpVersion();
    }

    public function down(): void {
        if (!Schema::hasTable('system_menu')) return;
        DB::table('system_menu')->whereIn('menu_code', array_keys(self::MENUS))->where('page_component', 'Quality/InspectionDefect')
            ->update(['url_path' => null, 'page_component' => null, 'page_options' => null, 'read_only' => 'N']);
        app(\MesCore\Menu\Services\MenuPermissionService::class)->bumpVersion();
    }
};
