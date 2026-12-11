<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// 현물품 ( 12-09 · 현물수정 재설계 1단계 ) — 품목 소분류 REPAIR( 현물 ) · 원래 품목( base_item_idx )
//   현물품은 품목을 처음 현물 입고할 때 자동으로 만든다 ( RepairItemService — 품번-RP )
//   현물 입고 ( 2단계 · RepairStockService ) : 새 LOT 출처 REPAIR ( 생산완료품을 바꾼 것이면 parent_lot_idx = 원래 LOT )
//   공정 중 전환 ( 5단계 ) : 진행 중 작업지시를 멈추고 남은 수량을 현물품으로 — 그 지시 = stock_txn.repair_work_order_idx ( 취소하면 지시를 다시 연다 )
//   현물수정관리 메뉴( 2005 )는 시스템 설정 「현물수정 사용」( feature.repair · 기본 끔 )이 켜져야 보인다
return new class extends Migration {

    private const KIND_COMMENT = '소분류 ( 자재: RAW 원자재 · SUB 부자재 · OUTSOURCED 외주가공품 / 제품: FINISHED 완제품 · SEMI 반제품 · REPAIR 현물 / SET 세트 / TOOL 공구 )';
    private const LOT_SOURCES     = "'PURCHASE','PRODUCTION','RETURN','LEFTOVER','PROCESS','CONVERT','SUBCON'";
    private const LOT_COMMENT     = '출처 ( PROCESS = 공정 LOT · CONVERT = 재고조정의 LOT 전환 · 분리 · SUBCON = 품목 외주 입고 · REPAIR = 현물 입고 )';
    private const OLD_LOT_COMMENT = '출처 ( PROCESS = 공정 LOT · CONVERT = 재고조정의 LOT 전환 · 분리 · SUBCON = 품목 외주 입고 )';
    private const OLD_COMMENT  = '소분류 ( 자재: RAW 원자재 · SUB 부자재 · OUTSOURCED 외주가공품 / 제품: FINISHED 완제품 · SEMI 반제품 / SET 세트 / TOOL 공구 )';

    public function up(): void {
        if (Schema::hasTable('item')) {
            DB::statement("ALTER TABLE item MODIFY item_kind ENUM('RAW','SUB','OUTSOURCED','FINISHED','SEMI','REPAIR','SET','TOOL') NOT NULL COMMENT '" . self::KIND_COMMENT . "'");
            if (!Schema::hasColumn('item', 'base_item_idx')) {
                Schema::table('item', function (Blueprint $table) {
                    $table->unsignedBigInteger('base_item_idx')->nullable()->after('item_kind')->comment('원래 품목 ( 현물품 REPAIR 일 때 )');
                    $table->index('base_item_idx');
                });
            }
        }
        if (Schema::hasTable('lot')) {
            DB::statement("ALTER TABLE `lot` MODIFY `source` ENUM(" . self::LOT_SOURCES . ",'REPAIR') NOT NULL COMMENT '" . self::LOT_COMMENT . "'");
        }
        if (Schema::hasTable('stock_txn') && !Schema::hasColumn('stock_txn', 'repair_work_order_idx')) {
            Schema::table('stock_txn', function (Blueprint $table) {
                $table->unsignedBigInteger('repair_work_order_idx')->nullable()->after('inspection_idx')->comment('현물 입고 · 공정 중 전환으로 멈춘 작업지시 ( txn_type IN_REPAIR )');
                $table->index('repair_work_order_idx');
            });
        }
        // 설치된 곳의 현물수정관리 메뉴 — 기능 스위치에 묶는다 ( 새 설치는 config/menus.php )
        if (Schema::hasTable('system_menu')) {
            DB::table('system_menu')->where('page_component', 'Order/RepairOrderManage')->update(['feature_key' => 'feature.repair']);
            app(\MesCore\Menu\Services\MenuPermissionService::class)->bumpVersion();
        }
    }

    public function down(): void {
        if (Schema::hasTable('system_menu')) {
            DB::table('system_menu')->where('page_component', 'Order/RepairOrderManage')->update(['feature_key' => null]);
        }
        if (Schema::hasColumn('stock_txn', 'repair_work_order_idx')) {
            Schema::table('stock_txn', fn (Blueprint $table) => $table->dropColumn('repair_work_order_idx'));
        }
        DB::table('lot')->where('source', 'REPAIR')->update(['source' => 'CONVERT']);
        DB::statement("ALTER TABLE `lot` MODIFY `source` ENUM(" . self::LOT_SOURCES . ") NOT NULL COMMENT '" . self::OLD_LOT_COMMENT . "'");
        if (Schema::hasColumn('item', 'base_item_idx')) {
            Schema::table('item', fn (Blueprint $table) => $table->dropColumn('base_item_idx'));
        }
        DB::table('item')->where('item_kind', 'REPAIR')->update(['item_kind' => 'FINISHED']);
        DB::statement("ALTER TABLE item MODIFY item_kind ENUM('RAW','SUB','OUTSOURCED','FINISHED','SEMI','SET','TOOL') NOT NULL COMMENT '" . self::OLD_COMMENT . "'");
    }
};
