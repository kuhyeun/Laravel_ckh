<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// 설비 위치 지정 ( 11-30 ) — 설비관리 [설비 위치 지정] 의 배치도 ( 회사 전체에 한 장 )
//   박스 한 개 = 한 줄 : 설비( EQUIP · equipment_idx ) / 구역( ZONE · 통로 · 사무실 등 글자 박스 )
//   좌표 = 1600 × 900 기준 ( 화면은 비율로 줄여 그린다 ) · 저장 = 통째로 바꿔 쓴다
//   나중에 모니터링 「위치별 상태정보」 가 이 값으로 배치도를 그린다
return new class extends Migration {

    public function up(): void {
        Schema::create('equipment_layout', function (Blueprint $table) {
            $table->id('equipment_layout_idx')->comment('배치 박스 IDX');
            $table->enum('kind', ['EQUIP', 'ZONE'])->comment('EQUIP 설비 / ZONE 구역 박스');
            $table->foreignId('equipment_idx')->nullable()->comment('설비 IDX ( EQUIP )')->constrained(table: 'equipment', column: 'equipment_idx')->cascadeOnDelete();
            $table->string('label', 60)->nullable()->comment('구역 글자 ( ZONE )');
            $table->integer('x')->default(0)->comment('왼쪽 ( 1600 × 900 기준 )');
            $table->integer('y')->default(0)->comment('위');
            $table->unsignedInteger('w')->default(120)->comment('너비');
            $table->unsignedInteger('h')->default(60)->comment('높이');
            $table->unsignedSmallInteger('sort_order')->default(0)->comment('그리는 순서 ( 뒤가 위 )');
            $table->integer('create_account_idx')->comment('등록자');
            $table->timestamp('create_datetime')->useCurrent()->comment('등록일');

            $table->unique('equipment_idx');
            $table->comment('설비 배치도 ( 설비 위치 지정 )');
        });
    }

    public function down(): void {
        Schema::dropIfExists('equipment_layout');
    }
};
