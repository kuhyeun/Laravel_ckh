<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// 수주이력관리 ( 2003 · 11-30 ) — 수주 변경 이력 + 메뉴 연결
//   sales_order_change_log : 등록 · 수정 · 상태 · 날짜 수정 · 취소 · 삭제 때 한 줄 ( 바뀐 칸만 JSON ) — SalesOrderHistory 가 남긴다
//     수주를 지워도 남긴다 ( 외래키 없음 · 수주번호를 같이 적어 둔다 )
//   메뉴 2003 「수주이력관리 ( 미개발 )」 숨김 자리에 화면을 붙인다 ( 조회 전용 · Order/SalesHistory )
return new class extends Migration {

    public function up(): void {
        if (!Schema::hasTable('sales_order_change_log')) {
            Schema::create('sales_order_change_log', function (Blueprint $table) {
                $table->id('log_idx')->comment('이력 IDX');
                $table->unsignedBigInteger('sales_order_idx')->comment('수주 ( 외래키 없음 — 지워도 이력은 남긴다 )');
                $table->string('order_no', 30)->comment('수주번호 ( 그때 값 )');
                $table->enum('action', ['CREATE', 'UPDATE', 'STATUS', 'DATES', 'CANCEL', 'DELETE'])->comment('등록 · 수정 · 상태 · 날짜 수정 · 취소 · 삭제');
                $table->json('changes')->nullable()->comment('바뀐 내용 [ { scope head|line , … } ]');
                $table->decimal('total_before', 18, 2)->nullable()->comment('바뀌기 전 합계 금액');
                $table->decimal('total_after', 18, 2)->nullable()->comment('바뀐 뒤 합계 금액');
                $table->integer('account_idx')->nullable()->comment('한 사람');
                $table->dateTime('created_at')->comment('한 때');

                $table->index(['sales_order_idx', 'log_idx']);
                $table->index('created_at');
                $table->comment('수주 변경 이력');
            });
        }

        if (Schema::hasTable('system_menu')) {
            DB::table('system_menu')->where('menu_code', '2003')->whereNull('page_component')->update([
                'menu_name' => '수주이력관리', 'url_path' => '/order/history', 'page_component' => 'Order/SalesHistory',
                'read_only' => 'Y', 'is_use' => 'Y', 'is_display' => 'Y',
            ]);
            app(\MesCore\Menu\Services\MenuPermissionService::class)->bumpVersion();
        }
    }

    public function down(): void {
        if (Schema::hasTable('system_menu')) {
            DB::table('system_menu')->where('menu_code', '2003')->where('page_component', 'Order/SalesHistory')->update([
                'menu_name' => '수주이력관리 ( 미개발 )', 'url_path' => null, 'page_component' => null, 'read_only' => 'N', 'is_display' => 'N',
            ]);
            app(\MesCore\Menu\Services\MenuPermissionService::class)->bumpVersion();
        }
        Schema::dropIfExists('sales_order_change_log');
    }
};
