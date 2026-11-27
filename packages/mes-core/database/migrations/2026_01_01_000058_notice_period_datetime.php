<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// 공지 게시 기간에 시간까지 ( 11-27 ) — start_date · end_date : DATE → DATETIME
//   이미 있던 종료일은 그날 끝( 23:59:59 )으로 — 날짜만 있던 때는 그날까지 보였으므로
return new class extends Migration {

    public function up(): void {
        if (!Schema::hasTable('notice')) return;
        DB::statement("ALTER TABLE notice MODIFY start_date DATETIME NULL COMMENT '게시 시작 일시 ( 비우면 처음부터 )'");
        DB::statement("ALTER TABLE notice MODIFY end_date DATETIME NULL COMMENT '게시 종료 일시 ( 비우면 끝없이 · 그 시각까지 보임 )'");
        DB::table('notice')->whereNotNull('end_date')->whereRaw('TIME(end_date) = ?', ['00:00:00'])
            ->update(['end_date' => DB::raw("TIMESTAMP(DATE(end_date), '23:59:59')")]);
    }

    public function down(): void {
        if (!Schema::hasTable('notice')) return;
        DB::statement("ALTER TABLE notice MODIFY start_date DATE NULL COMMENT '게시 시작일 ( 비우면 처음부터 )'");
        DB::statement("ALTER TABLE notice MODIFY end_date DATE NULL COMMENT '게시 종료일 ( 비우면 끝없이 )'");
    }
};
