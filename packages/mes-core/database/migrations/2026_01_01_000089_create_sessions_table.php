<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// 세션 테이블 ( 12-04 · 운영 SESSION_DRIVER=database — docs/운영배포-가이드.md )
//   운영은 업데이트 때 컨테이너를 바꾸므로 세션을 파일( 컨테이너 안 )에 두면 모두 로그아웃된다 → DB 에 둔다
//   개발( SESSION_DRIVER=file )은 이 테이블을 쓰지 않는다 · Laravel 기본 세션 테이블과 같은 모양
return new class extends Migration {

    public function up(): void {
        if (!Schema::hasTable('sessions')) {
            Schema::create('sessions', function (Blueprint $table) {
                $table->string('id')->primary();
                $table->unsignedBigInteger('user_id')->nullable()->index()->comment('로그인 계정 ( account_idx )');
                $table->string('ip_address', 45)->nullable();
                $table->text('user_agent')->nullable();
                $table->longText('payload');
                $table->integer('last_activity')->index();
                $table->comment('세션 ( 운영 SESSION_DRIVER=database )');
            });
        }
    }

    public function down(): void {
        Schema::dropIfExists('sessions');
    }
};
