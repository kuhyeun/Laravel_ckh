<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// 대분류 세트 ( 11-27 ) — item_type 에 SET 추가 ( 소분류는 이미 SET 이 있어 그대로 — 세트 품목은 item_kind = SET )
//   제품 소분류였던 세트( PRODUCT + SET )가 있으면 대분류도 세트로
return new class extends Migration {

    private const COMMENT = '대분류 ( MATERIAL 자재 / PRODUCT 제품 / SET 세트 )';

    public function up(): void {
        if (!Schema::hasTable('item')) return;
        DB::statement("ALTER TABLE item MODIFY item_type ENUM('MATERIAL','PRODUCT','SET') NOT NULL COMMENT '" . self::COMMENT . "'");
        DB::table('item')->where('item_type', 'PRODUCT')->where('item_kind', 'SET')->update(['item_type' => 'SET']);
    }

    public function down(): void {
        if (!Schema::hasTable('item')) return;
        DB::table('item')->where('item_type', 'SET')->update(['item_type' => 'PRODUCT']);
        DB::statement("ALTER TABLE item MODIFY item_type ENUM('MATERIAL','PRODUCT') NOT NULL COMMENT '대분류 ( MATERIAL 자재 / PRODUCT 제품 )'");
    }
};
