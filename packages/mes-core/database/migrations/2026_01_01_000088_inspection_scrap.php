<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// 검사 불량 폐기 ( 12-03 · 출하검사 부분 합격 ) — 불합격 수량을 재고에서 빼는 전표( stock_txn · txn_type SCRAP_INSP )가 어느 검사에서 나왔는지
//   검사를 취소하면 이 전표를 되돌리고 출하 줄 수량 · LOT 지정을 되살린다
return new class extends Migration {

    public function up(): void {
        if (!Schema::hasColumn('stock_txn', 'inspection_idx')) {
            Schema::table('stock_txn', function (Blueprint $table) {
                $table->unsignedBigInteger('inspection_idx')->nullable()->after('subcon_issue_idx')->comment('검사 불량 폐기의 검사 ( txn_type SCRAP_INSP )');
                $table->index('inspection_idx');
            });
        }
    }

    public function down(): void {
        if (Schema::hasColumn('stock_txn', 'inspection_idx')) {
            Schema::table('stock_txn', function (Blueprint $table) {
                $table->dropIndex(['inspection_idx']);
                $table->dropColumn('inspection_idx');
            });
        }
    }
};
