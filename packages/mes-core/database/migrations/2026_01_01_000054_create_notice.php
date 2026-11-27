<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// 공지사항 ( 11-27 · 기준정보관리 > 공지사항 1019 ) — 모니터링 화면 아래에 흐르는 공지
//   여러 개 → 순서대로 ◆ 로 이어 붙인다 · 게시 기간( 비우면 항상 ) · 사용( 끄면 숨김 )
//   흐름 시간( 한 바퀴 초 )은 시스템 설정 monitor.notice_sec
//   처음엔 모니터링 예시 공지를 넣어 둔다 ( 고치거나 지우면 된다 )
return new class extends Migration {

    public function up(): void {
        if (!Schema::hasTable('notice')) {
            Schema::create('notice', function (Blueprint $table) {
                $table->id('notice_idx');
                $table->string('content', 200)->comment('공지 내용');
                $table->integer('sort_order')->default(0)->comment('순서 ( 작을수록 먼저 )');
                $table->date('start_date')->nullable()->comment('게시 시작일 ( 비우면 처음부터 )');
                $table->date('end_date')->nullable()->comment('게시 종료일 ( 비우면 끝없이 )');
                $table->char('is_use', 1)->default('Y')->comment('사용 ( N = 숨김 )');
                $table->integer('create_account_idx')->default(0)->comment('등록자');
                $table->timestamp('create_datetime')->useCurrent()->comment('등록일');
                $table->integer('update_account_idx')->nullable()->comment('수정자');
                $table->timestamp('update_datetime')->nullable()->comment('수정일');

                $table->index(['is_use', 'sort_order']);
                $table->comment('공지사항 ( 모니터링 화면 아래 흐르는 글 )');
            });

            $now = now();
            foreach ([
                '안전제일! 작업 전 보호구 착용 필수입니다.',
                '정기 안전교육은 매주 금요일 14시에 진행됩니다.',
                '품질 이상 발생 시 즉시 반장에게 보고 바랍니다.',
            ] as $i => $text) {
                DB::table('notice')->insert(['content' => $text, 'sort_order' => $i + 1, 'is_use' => 'Y', 'create_account_idx' => 0, 'create_datetime' => $now]);
            }
        }
    }

    public function down(): void {
        Schema::dropIfExists('notice');
    }
};
