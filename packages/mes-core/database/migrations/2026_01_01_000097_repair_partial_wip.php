<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// 공정 중 현물 전환 — 일부만 ( 12-14 )
//   전에는 전환하면 작업지시가 무조건 완료됐다 ( 일부만 넘기면 나머지가 그냥 끝남 )
//   이제 전환한 수량만 지시에서 뺀다 — 만들 수량 = 지시 수량 − 현물 전환 수량 · 남은 수량을 다 넘길 때만 지시 완료
//   수주에서 만든 지시면 그 수주 줄에도 같은 수량을 남긴다 — 남은 출하 = 수량 − 출하 − 현물 전환 ( 다시 만든 현물은 현물수정 수주로 출하 )
//   work_order_source.repair_qty : 지시의 전환 수량을 어느 수주 줄에서 뺐는지 ( 취소 때 되돌림 )
return new class extends Migration {

    public function up(): void {
        if (Schema::hasTable('work_order') && !Schema::hasColumn('work_order', 'repair_qty')) {
            Schema::table('work_order', function (Blueprint $table) {
                $table->decimal('repair_qty', 18, 6)->default(0)->after('target_qty')->comment('공정 중 현물 전환 수량 ( 만들 수량 = 지시 수량 − 이것 )');
            });
        }
        if (Schema::hasTable('work_order_source') && !Schema::hasColumn('work_order_source', 'repair_qty')) {
            Schema::table('work_order_source', function (Blueprint $table) {
                $table->decimal('repair_qty', 18, 6)->default(0)->after('produced_qty')->comment('이 수주 줄에서 현물 전환으로 뺀 수량');
            });
        }
        if (Schema::hasTable('sales_order_line') && !Schema::hasColumn('sales_order_line', 'repair_qty')) {
            Schema::table('sales_order_line', function (Blueprint $table) {
                $table->decimal('repair_qty', 18, 6)->default(0)->after('shipped_qty')->comment('공정 중 현물 전환 수량 ( 남은 출하에서 뺀다 )');
            });
        }
    }

    public function down(): void {
        foreach (['work_order', 'work_order_source', 'sales_order_line'] as $t) {
            if (Schema::hasColumn($t, 'repair_qty')) {
                Schema::table($t, fn (Blueprint $table) => $table->dropColumn('repair_qty'));
            }
        }
    }
};
