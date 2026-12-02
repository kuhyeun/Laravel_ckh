<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// 절단 ( 12-02 · 자재관리 > 절단관리 ) — 전표는 stock_txn( txn_type CUT )을 그대로 쓴다
//   절단 치수 : 결과 줄마다 표기용 글자 ( 예: 「Φ10 × 1000」 · 「1000mm × 5」 ) — 계산에는 쓰지 않는다
return new class extends Migration {

    public function up(): void {
        if (!Schema::hasColumn('stock_txn_line', 'cut_spec')) {
            Schema::table('stock_txn_line', function (Blueprint $table) {
                $table->string('cut_spec', 100)->nullable()->after('remark')->comment('절단 치수 ( 표기용 · 절단 전표 CUT 의 결과 줄 )');
            });
        }
    }

    public function down(): void {
        if (Schema::hasColumn('stock_txn_line', 'cut_spec')) {
            Schema::table('stock_txn_line', fn (Blueprint $table) => $table->dropColumn('cut_spec'));
        }
    }
};
