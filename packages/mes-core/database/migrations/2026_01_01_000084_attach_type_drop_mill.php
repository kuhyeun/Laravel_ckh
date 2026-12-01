<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// 첨부 구분 밀시트 뺌 ( 12-01 · 현장에서만 쓰고 시스템에선 안 씀 ) — 고르지 못하게 : 쓴 파일이 없으면 코드 지움 · 있으면 사용 안 함( 이름은 남아 목록에 보인다 )
return new class extends Migration {

    public function up(): void {
        if (!Schema::hasTable('system_code')) return;
        $q = DB::table('system_code')->where('system_code_group_key', 'ATTACH_TYPE')->where('system_code_key', 'MILL');
        $used = Schema::hasTable('attachment') && DB::table('attachment')->where('category_code', 'MILL')->exists();
        $used ? $q->update(['is_use' => 'N']) : $q->delete();
    }

    public function down(): void {
        if (!Schema::hasTable('system_code')) return;
        $q = DB::table('system_code')->where('system_code_group_key', 'ATTACH_TYPE')->where('system_code_key', 'MILL');
        if ($q->exists()) {
            $q->update(['is_use' => 'Y']);
        } else {
            DB::table('system_code')->insert(['system_code_group_key' => 'ATTACH_TYPE', 'system_code_key' => 'MILL', 'system_code_name' => '밀시트', 'is_use' => 'Y', 'sort_order' => 3, 'create_account_idx' => 0]);
        }
    }
};
