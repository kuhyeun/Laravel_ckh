<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// 긴급 공지 ( 11-27 ) — 모니터링 화면에 잠깐 크게 띄우고 정한 시간이 지나면 사라지는 공지
//   공지 테이블에 is_urgent 만 더한다 · 기간 = start_date( 띄운 시각 ) ~ end_date( 끝 시각 ) · 한 번에 하나 ( 새로 띄우면 앞의 것은 끝 시각을 지금으로 )
//   일반 공지 목록 · 하단 흐르는 공지에는 나오지 않는다 · 지난 긴급 공지는 기록으로 남는다
return new class extends Migration {

    public function up(): void {
        if (!Schema::hasTable('notice') || Schema::hasColumn('notice', 'is_urgent')) return;
        Schema::table('notice', function (Blueprint $table) {
            $table->char('is_urgent', 1)->default('N')->after('is_use')->comment('긴급 공지 ( Y = 모니터링 화면에 크게 · 기간 동안만 )');
            $table->index(['is_urgent', 'end_date']);
        });
    }

    public function down(): void {
        if (!Schema::hasColumn('notice', 'is_urgent')) return;
        Schema::table('notice', function (Blueprint $table) {
            $table->dropIndex(['is_urgent', 'end_date']);
            $table->dropColumn('is_urgent');
        });
    }
};
