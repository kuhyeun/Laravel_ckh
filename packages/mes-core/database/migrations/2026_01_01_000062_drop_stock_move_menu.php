<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// 창고이동 메뉴 없앰 ( 11-27 ) — 자재관리 > 창고이동( 3007 · Stock/StockMove · 숨김 메뉴였다 )
//   창고이동은 재고관리 · 제품재고의 LOT 에서 ( 권한 = 그 재고 화면 쓰기 ) · 이력 · 취소 화면은 없다 ( 이동 기록은 LOT 입출고 이력 )
//   메뉴를 지우면 레벨 옵션 · 권한 템플릿 · 사용자별 권한 행도 같이 지워진다 ( cascade ) · 지난 이동 전표 · 원장은 그대로
return new class extends Migration {

    public function up(): void {
        DB::table('system_menu')->where('menu_code', '3007')->where('page_component', 'Stock/StockMove')->delete();
        if (class_exists(\MesCore\Menu\Services\MenuPermissionService::class)) {
            app(\MesCore\Menu\Services\MenuPermissionService::class)->bumpVersion();
        }
    }

    public function down(): void {
        // 되살리지 않는다 ( 화면 파일도 없앴다 )
    }
};
