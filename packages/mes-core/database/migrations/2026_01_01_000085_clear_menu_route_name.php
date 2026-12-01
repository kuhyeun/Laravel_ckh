<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// 메뉴 라우트명 비움 ( 12-01 ) — 예전 방식( 메뉴마다 이름 붙은 화면 라우트 )의 흔적 · 그 이름의 라우트가 하나도 없고 쓰는 곳 없음
//   화면은 url_path → page_component ( 제네릭 라우트 ) 로 열린다 · 칸은 남겨 둔다 ( 메뉴관리 입력칸만 뺌 )
return new class extends Migration {

    public function up(): void {
        if (Schema::hasColumn('system_menu', 'menu_route_name')) {
            DB::table('system_menu')->whereNotNull('menu_route_name')->update(['menu_route_name' => null]);
        }
    }

    public function down(): void {
        // 되돌릴 값 없음 ( 쓰이지 않던 값 )
    }
};
