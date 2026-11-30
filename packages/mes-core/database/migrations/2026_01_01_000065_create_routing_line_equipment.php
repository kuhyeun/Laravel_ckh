<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// 공정 줄 설비 ( 11-30 · 품목 공정별 설비 여러 개 + 우선순위 ) — 라우팅 ① 틀 · ② 품목 · ③ 수주의 공정 줄마다
//   priority : 1 = 가장 먼저 · 줄 안에서 1 · 2 · 3 순번 ( 겹치지 않음 )
//   설비 후보 = 그 공정의 설비( 공정관리 process_equipment ) 안에서만 — 공정관리에서 후보를 빼면 여기서도 빠진다
//   지정이 없으면 공정의 기본 설비를 쓴다 ( 지금과 같음 ) · 작업지시를 만들 때 1순위 설비가 기본값
//   나중의 자동 생산계획( AI )이 판단 자료로 쓴다
return new class extends Migration {

    public function up(): void {
        if (Schema::hasTable('routing_line_equipment')) return;
        Schema::create('routing_line_equipment', function (Blueprint $table) {
            $table->id('line_equipment_idx')->comment('공정 줄 설비 IDX');
            $table->foreignId('routing_line_idx')->comment('라우팅 공정 줄')->constrained(table: 'routing_line', column: 'routing_line_idx')->cascadeOnDelete();
            $table->foreignId('equipment_idx')->comment('설비')->constrained(table: 'equipment', column: 'equipment_idx')->restrictOnDelete();
            $table->unsignedSmallInteger('priority')->comment('우선순위 ( 1 = 가장 먼저 )');
            $table->unique(['routing_line_idx', 'equipment_idx']);
            $table->index('equipment_idx');
            $table->comment('라우팅 공정 줄 설비 ( 여러 개 · 우선순위 )');
        });
    }

    public function down(): void {
        Schema::dropIfExists('routing_line_equipment');
    }
};
