<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// 작업지시 날짜 변경 이력 ( 11-27 ) — 지시서의 착수 예정일 · 생산 기한이 실제로 바뀔 때 항목마다 한 줄
//   via : SAVE( 지시서 저장 ) · EDIT_DATE( 완료 지시서의 날짜만 고치기 ) — 등록 때 값은 남기지 않는다( 바뀐 것만 )
//   화면 : 작업지시 창의 「변경 이력」 · 목록 생산 기한 칸의 「변경 N」 ( 활동 로그와 별개로 사용자가 보는 이력 )
return new class extends Migration {

    public function up(): void {
        if (Schema::hasTable('work_order_date_log')) return;
        Schema::create('work_order_date_log', function (Blueprint $table) {
            $table->id('date_log_idx')->comment('날짜 변경 이력 IDX');
            $table->foreignId('sheet_idx')->comment('작업지시서')->constrained(table: 'work_order_sheet', column: 'sheet_idx')->cascadeOnDelete();
            $table->string('field', 10)->comment('항목 ( START = 착수 예정일 · DUE = 생산 기한 )');
            $table->date('before_date')->nullable()->comment('바꾸기 전');
            $table->date('after_date')->nullable()->comment('바꾼 뒤');
            $table->string('via', 20)->comment('바꾼 곳 ( SAVE = 지시서 저장 · EDIT_DATE = 날짜만 고치기 )');
            $table->integer('changed_by')->comment('바꾼 사람');
            $table->dateTime('changed_at')->comment('바꾼 일시');
            $table->index(['sheet_idx', 'changed_at']);
            $table->comment('작업지시 날짜 변경 이력 ( 착수 예정일 · 생산 기한 )');
        });
    }

    public function down(): void {
        Schema::dropIfExists('work_order_date_log');
    }
};
