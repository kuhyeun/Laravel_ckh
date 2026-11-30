<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// 거래명세서 줄 → 수주 줄 ( 11-30 · 수주 금액관리의 「명세서 금액」 )
//   직접 발행 : [수주 품목 가져오기] 로 넣은 줄 / 출하 명세서 : 합친 줄이 한 수주 줄에서만 왔을 때
//   비어 있는 출하 명세서 줄은 수주 금액관리가 그 출하의 같은 품목 줄에 수량 비율로 나눠 붙인다
return new class extends Migration {

    public function up(): void {
        if (!Schema::hasColumn('invoice_line', 'sales_order_line_idx')) {
            Schema::table('invoice_line', function (Blueprint $table) {
                $table->unsignedBigInteger('sales_order_line_idx')->nullable()->after('item_idx')->comment('수주 줄 ( 있으면 — 수주 금액관리 )');
                $table->index('sales_order_line_idx');
            });
        }
    }

    public function down(): void {
        if (Schema::hasColumn('invoice_line', 'sales_order_line_idx')) {
            Schema::table('invoice_line', function (Blueprint $table) {
                $table->dropIndex(['sales_order_line_idx']);
                $table->dropColumn('sales_order_line_idx');
            });
        }
    }
};
