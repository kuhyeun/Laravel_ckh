<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use MesCore\Config\Models\Item;

// 재질 코드 ( 11-27 ) — 품목관리 재질을 규격처럼 코드관리( 그룹 MATERIAL )에서 고른다
//   그룹이 없으면 만들고, 이미 품목에 들어 있는 재질을 코드로 옮긴다 ( 코드키 = 비교 값 — Item::specKey · 코드명 = 처음 나온 그대로 )
//   이후 없는 재질은 품목 저장 · 엑셀 등록 때 자동으로 더해진다 ( SpecCodeService::ensureMaterial )
return new class extends Migration {

    public function up(): void {
        if (!Schema::hasTable('system_code_group') || !Schema::hasTable('item')) return;
        $now = now()->format('Y-m-d H:i:s');
        if (!DB::table('system_code_group')->where('system_code_group_key', 'MATERIAL')->exists()) {
            DB::table('system_code_group')->insert([
                'system_code_group_key'  => 'MATERIAL',
                'system_code_group_name' => '재질',
                'system_code_group_desc' => '품목 재질 ( 품목관리 재질 고르기 — 없는 재질은 품목 저장 때 자동 추가 · 코드키는 재질 비교 값 )',
                'create_account_idx'     => 0,
                'create_datetime'        => $now,
            ]);
        }
        $have = DB::table('system_code')->where('system_code_group_key', 'MATERIAL')->pluck('system_code_key')->all();
        $have = array_flip($have);
        $sort = (int) DB::table('system_code')->where('system_code_group_key', 'MATERIAL')->max('sort_order');
        $names = DB::table('item')->whereNotNull('material')->where('material', '<>', '')->orderBy('item_idx')->pluck('material');
        foreach ($names as $name) {
            $name = trim($name);
            $key  = Item::specKey($name);
            if ($key === '' || isset($have[$key])) continue;
            $have[$key] = true;
            DB::table('system_code')->insert([
                'system_code_group_key' => 'MATERIAL',
                'system_code_key'       => $key,
                'system_code_name'      => mb_substr($name, 0, 200),
                'is_use'                => 'Y',
                'sort_order'            => min(9999, ++$sort),
                'create_account_idx'    => 0,
                'create_datetime'       => $now,
            ]);
        }
    }

    public function down(): void {
        // 코드는 남긴다 ( 업체가 코드관리에서 고친 값일 수 있다 )
    }
};
