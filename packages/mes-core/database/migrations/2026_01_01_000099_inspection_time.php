<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// 검사 시작일시 · 종료일시 ( 12-17 ) — 모든 품질검사( 수입 · 공정 회차 · 초중종 · 출하 · 외주 )
//   검사일시( inspected_at )는 그대로 = 재고 · 불량에 잡히는 시각 / 시작 · 종료 = 실제로 검사한 시간( 검사자별 합계 )
//   전에 저장한 검사는 비어 있다 ( 시간 합계에서 빠지고 「시간 미입력」 으로 센다 )
return new class extends Migration {

    public function up(): void {
        if (Schema::hasTable('inspection') && !Schema::hasColumn('inspection', 'started_at')) {
            Schema::table('inspection', function (Blueprint $table) {
                $table->dateTime('started_at')->nullable()->after('fail_qty')->comment('검사 시작일시');
                $table->dateTime('ended_at')->nullable()->after('started_at')->comment('검사 종료일시');
            });
        }
    }

    public function down(): void {
        if (Schema::hasColumn('inspection', 'started_at')) {
            Schema::table('inspection', function (Blueprint $table) {
                $table->dropColumn(['started_at', 'ended_at']);
            });
        }
    }
};
