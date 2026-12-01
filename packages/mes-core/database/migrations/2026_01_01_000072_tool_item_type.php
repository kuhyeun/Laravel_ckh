<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// 공구 ( 11-30 · 설비관리 > 공구 관리 9003 ) — 공구는 품목 표에 대분류 TOOL 로 둔다 ( 발주 · 입고 · 재고를 그대로 쓰려고 )
//   item_type · item_kind 에 TOOL 추가 ( 소분류도 TOOL 하나 — 공구 분류는 tool_info.tool_group )
//   공구는 수량으로만 관리 ( LOT 없음 · 수입검사 없음 ) · 적정 재고 = item.safety_stock
//   품목관리 · BOM · 수주 · 작업지시 · 자재 · 제품 재고에는 안 나온다 ( 발주 · 입고 품목 고르기에서만 )
//   tool_info : 공구 전용 칸 ( 분류 · 주 사용 설비 · 보관 위치 · 비고 )
//   공통코드 TOOL_GROUP : 공구 분류 ( 없는 것만 )
return new class extends Migration {

    private const TYPE_COMMENT = '대분류 ( MATERIAL 자재 / PRODUCT 제품 / SET 세트 / TOOL 공구 )';
    private const KIND_COMMENT = '소분류 ( 자재: RAW 원자재 · SUB 부자재 · OUTSOURCED 외주가공품 / 제품: FINISHED 완제품 · SEMI 반제품 / SET 세트 / TOOL 공구 )';

    private const GROUPS = [
        'CUTTING' => '절삭공구',
        'JIG'     => '지그',
        'GAUGE'   => '측정구',
        'MOLD'    => '금형',
        'HAND'    => '수공구',
        'ETC'     => '기타',
    ];

    public function up(): void {
        if (Schema::hasTable('item')) {
            DB::statement("ALTER TABLE item MODIFY item_type ENUM('MATERIAL','PRODUCT','SET','TOOL') NOT NULL COMMENT '" . self::TYPE_COMMENT . "'");
            DB::statement("ALTER TABLE item MODIFY item_kind ENUM('RAW','SUB','OUTSOURCED','FINISHED','SEMI','SET','TOOL') NOT NULL COMMENT '" . self::KIND_COMMENT . "'");
        }

        if (!Schema::hasTable('tool_info')) {
            Schema::create('tool_info', function (Blueprint $table) {
                $table->unsignedBigInteger('item_idx')->primary()->comment('품목 IDX ( 대분류 TOOL )');
                $table->string('tool_group', 100)->nullable()->comment('공구 분류 ( 공통코드 TOOL_GROUP )');
                $table->unsignedBigInteger('equipment_idx')->nullable()->comment('주 사용 설비');
                $table->string('location', 100)->nullable()->comment('보관 위치');
                $table->string('remark', 500)->nullable()->comment('비고');
                $table->integer('create_account_idx')->comment('등록자');
                $table->timestamp('create_datetime')->useCurrent()->comment('등록일');
                $table->integer('update_account_idx')->nullable()->comment('수정자');
                $table->timestamp('update_datetime')->nullable()->useCurrentOnUpdate()->comment('수정일');

                $table->index('tool_group');
                $table->index('equipment_idx');
                $table->foreign('item_idx')->references('item_idx')->on('item')->cascadeOnDelete();
                $table->comment('공구 정보 ( 품목 대분류 TOOL 의 공구 전용 칸 )');
            });
        }

        if (Schema::hasTable('system_code_group') && !DB::table('system_code_group')->where('system_code_group_key', 'TOOL_GROUP')->exists()) {
            DB::table('system_code_group')->insert([
                'system_code_group_key'  => 'TOOL_GROUP',
                'system_code_group_name' => '공구 분류',
                'system_code_group_desc' => '공구 관리의 분류 ( 절삭공구 · 지그 · 측정구 … )',
                'create_account_idx'     => 0,
            ]);
            $sort = 0;
            foreach (self::GROUPS as $key => $name) {
                DB::table('system_code')->insertOrIgnore([
                    'system_code_group_key' => 'TOOL_GROUP', 'system_code_key' => $key, 'system_code_name' => $name,
                    'is_use' => 'Y', 'sort_order' => ++$sort, 'create_account_idx' => 0,
                ]);
            }
        }
    }

    public function down(): void {
        Schema::dropIfExists('tool_info');
        if (Schema::hasTable('item') && !DB::table('item')->where('item_type', 'TOOL')->exists()) {
            DB::statement("ALTER TABLE item MODIFY item_kind ENUM('RAW','SUB','OUTSOURCED','FINISHED','SEMI','SET') NOT NULL COMMENT '소분류'");
            DB::statement("ALTER TABLE item MODIFY item_type ENUM('MATERIAL','PRODUCT','SET') NOT NULL COMMENT '대분류 ( MATERIAL 자재 / PRODUCT 제품 / SET 세트 )'");
        }
        if (Schema::hasTable('system_code_group')) {
            DB::table('system_code')->where('system_code_group_key', 'TOOL_GROUP')->delete();
            DB::table('system_code_group')->where('system_code_group_key', 'TOOL_GROUP')->delete();
        }
    }
};
