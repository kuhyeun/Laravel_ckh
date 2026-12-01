<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// 공구 관리 2단계 ( 11-30 · 설비관리 > 공구 관리 9003 )
//   공구 입고( 구매 외 : 반납 · 기타 ) · 출고( 지급 · 폐기 · 기타 )는 수불 전표 TOOL_IN · TOOL_OUT ( LOT 없음 — lot_idx 0 · 사유는 stock_txn_line.reason_code )
//   tool_txn : 출고의 대상( 설비 · 작업자 ) — 전표 줄 하나에 한 행
//   메뉴 9003 「공구 관리」에 화면을 붙인다 ( Equip/ToolManage )
return new class extends Migration {

    public function up(): void {
        if (!Schema::hasTable('tool_txn')) {
            Schema::create('tool_txn', function (Blueprint $table) {
                $table->unsignedBigInteger('stock_txn_line_idx')->primary()->comment('수불 전표 줄 ( TOOL_IN · TOOL_OUT )');
                $table->unsignedBigInteger('equipment_idx')->nullable()->comment('대상 설비 ( 지급 )');
                $table->integer('worker_idx')->nullable()->comment('대상 작업자 ( 지급 · 반납 — account_member )');

                $table->index('equipment_idx');
                $table->foreign('stock_txn_line_idx')->references('stock_txn_line_idx')->on('stock_txn_line')->cascadeOnDelete();
                $table->comment('공구 입출고 대상 ( 설비 · 작업자 )');
            });
        }

        if (Schema::hasTable('system_menu')) {
            DB::table('system_menu')->where('menu_code', '9003')->whereNull('page_component')->update([
                'url_path' => '/equip/tool', 'page_component' => 'Equip/ToolManage',
            ]);
            app(\MesCore\Menu\Services\MenuPermissionService::class)->bumpVersion();
        }
    }

    public function down(): void {
        if (Schema::hasTable('system_menu')) {
            DB::table('system_menu')->where('menu_code', '9003')->where('page_component', 'Equip/ToolManage')->update(['url_path' => null, 'page_component' => null]);
            app(\MesCore\Menu\Services\MenuPermissionService::class)->bumpVersion();
        }
        Schema::dropIfExists('tool_txn');
    }
};
