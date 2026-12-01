<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// 수주 품목 도면 버전 ( 12-01 ) — 이 수주 품목을 어느 도면 버전으로 받았나 ( drawing_version · 도면 버전 관리와 같은 데이터 )
//   저장할 때 고르지 않았으면 그 품목의 최신 버전을 넣는다 ( 나중에 버전이 바뀌어도 수주 당시 버전이 남는다 )
//   있던 수주 품목( 제품 )도 지금 최신 버전으로 한 번 채운다 · 버전을 지우면 비워진다
return new class extends Migration {

    public function up(): void {
        if (!Schema::hasTable('sales_order_line') || Schema::hasColumn('sales_order_line', 'drawing_version_idx')) return;
        Schema::table('sales_order_line', function (Blueprint $table) {
            $table->unsignedBigInteger('drawing_version_idx')->nullable()->after('item_idx')->comment('도면 버전 ( 수주 당시 · 비우면 저장 때 최신 )');
            $table->foreign('drawing_version_idx')->references('drawing_version_idx')->on('drawing_version')->nullOnDelete();
        });
        if (Schema::hasTable('drawing_version')) {
            $latest = DB::table('drawing_version')->groupBy('item_idx')->selectRaw('item_idx, MAX(drawing_version_idx) AS idx')->pluck('idx', 'item_idx');
            foreach ($latest as $itemIdx => $idx) {
                DB::table('sales_order_line')->where('item_idx', $itemIdx)->whereNull('drawing_version_idx')->update(['drawing_version_idx' => $idx]);
            }
        }
    }

    public function down(): void {
        if (!Schema::hasTable('sales_order_line') || !Schema::hasColumn('sales_order_line', 'drawing_version_idx')) return;
        Schema::table('sales_order_line', function (Blueprint $table) {
            $table->dropForeign(['drawing_version_idx']);
            $table->dropColumn('drawing_version_idx');
        });
    }
};
