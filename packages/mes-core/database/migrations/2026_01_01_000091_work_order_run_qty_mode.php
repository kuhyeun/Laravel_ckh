<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// 실적 기본 수량 ( 12-08 ) — 실적 등록 창의 양품 수량에 미리 넣을 값
//   ONE = 1개 · ALL = 지시 수량 전체( 남은 수량 ) · NULL = 빈칸( 이 기능 전에 만든 지시 )
return new class extends Migration {

    public function up(): void {
        if (!Schema::hasColumn('work_order', 'run_qty_mode')) {
            Schema::table('work_order', function (Blueprint $table) {
                $table->string('run_qty_mode', 10)->nullable()->after('scan_qty')->comment('실적 기본 수량 ( ONE 1개 · ALL 남은 전체 · NULL 빈칸 )');
            });
        }
    }

    public function down(): void {
        if (Schema::hasColumn('work_order', 'run_qty_mode')) {
            Schema::table('work_order', function (Blueprint $table) {
                $table->dropColumn('run_qty_mode');
            });
        }
    }
};
