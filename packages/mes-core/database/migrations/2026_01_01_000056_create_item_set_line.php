<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// 세트 구성 ( 11-27 · 세트 = 대분류 SET ) — 세트에 어떤 품목이 들어 있는가만 ( 수량 없음 )
//   구성품 = 제품 · 판매 여부가 켜진 자재 · 수주에서 세트를 고르면 구성품이 수주 줄로 들어간다 ( 세트 자체는 저장하지 않음 )
//   그 밖의 메뉴( 생산 · 재고 · 출하 )는 세트를 쓰지 않는다
return new class extends Migration {

    public function up(): void {
        if (Schema::hasTable('item_set_line')) return;
        Schema::create('item_set_line', function (Blueprint $table) {
            $table->id('item_set_line_idx');
            $table->unsignedBigInteger('set_item_idx')->comment('세트 품목');
            $table->unsignedBigInteger('child_item_idx')->comment('구성 품목 ( 제품 · 판매 자재 )');
            $table->integer('seq')->default(0)->comment('순서');
            $table->integer('create_account_idx')->default(0)->comment('등록자');
            $table->timestamp('create_datetime')->useCurrent()->comment('등록일');

            $table->unique(['set_item_idx', 'child_item_idx']);
            $table->index('child_item_idx');
            $table->comment('세트 구성 ( 세트 품목 ↔ 구성 품목 )');
        });
    }

    public function down(): void {
        Schema::dropIfExists('item_set_line');
    }
};
