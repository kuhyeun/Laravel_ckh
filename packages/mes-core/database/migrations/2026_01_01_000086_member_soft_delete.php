<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// 사용자 삭제 ( 12-01 ) — 「미사용」( is_use N · 잠깐 막음 · 다시 켬 )과 따로 : 행은 남겨 과거 기록의 이름이 보이게
//   삭제하면 : deleted_at · deleted_by · is_use N · 이름 뒤 「 (삭제)」 · 아이디 뒤 「#del{idx}」( 같은 아이디로 새로 만들 수 있게 )
//              권한 · 알림 설정 · 받은 알림 · 그리드 설정은 지운다 ( MemberController )
return new class extends Migration {

    public function up(): void {
        if (!Schema::hasColumn('account_member', 'deleted_at')) {
            Schema::table('account_member', function (Blueprint $table) {
                $table->timestamp('deleted_at')->nullable()->after('is_use')->comment('삭제일 ( 있으면 삭제된 사용자 — 목록 · 로그인 · 고르기에서 빠짐 )');
                $table->integer('deleted_by')->nullable()->after('deleted_at')->comment('삭제한 사람');
            });
        }
    }

    public function down(): void {
        if (Schema::hasColumn('account_member', 'deleted_at')) {
            Schema::table('account_member', fn (Blueprint $table) => $table->dropColumn(['deleted_at', 'deleted_by']));
        }
    }
};
