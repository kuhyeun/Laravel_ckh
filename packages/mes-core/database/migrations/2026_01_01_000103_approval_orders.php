<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// 전자결재 2b ( 12-21 ) — 발주 · 수주에 결재 문서 칸 ( docs/전자결재-설계.md §4 )
//   A안 : 결재를 쓰면 확정은 결재 승인으로만 ( 승인되면 미확정 → 확정 ) · 요청 · 결과는 approval_doc 이 가진다
return new class extends Migration {

    private const TABLES = ['purchase_order', 'sales_order'];

    public function up(): void {
        foreach (self::TABLES as $t) {
            if (!Schema::hasColumn($t, 'approval_doc_idx')) {
                Schema::table($t, function (Blueprint $table) {
                    $table->unsignedBigInteger('approval_doc_idx')->nullable()->after('approval_status')->comment('전자결재 문서 ( 12-21 )');
                });
            }
        }
    }

    public function down(): void {
        foreach (self::TABLES as $t) {
            if (Schema::hasColumn($t, 'approval_doc_idx')) {
                Schema::table($t, fn (Blueprint $table) => $table->dropColumn('approval_doc_idx'));
            }
        }
    }
};
