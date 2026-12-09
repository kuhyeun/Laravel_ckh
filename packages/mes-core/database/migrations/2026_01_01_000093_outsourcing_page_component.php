<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// 외주 화면 파일을 Outsourcing 폴더로 ( 12-09 ) — 화면 경로( page_component ) Production/Subcon… → Outsourcing/Subcon…
//   메뉴( 권한 검사 기준 ) · 알림( 누르면 여는 화면 ) · 사용자별 열 설정
return new class extends Migration {

    private const PAGES  = ['SubconOrder', 'SubconIssue', 'SubconReceipt', 'SubconInspection', 'SubconHistory'];
    private const TABLES = ['system_menu', 'notification', 'user_grid_setting'];

    public function up(): void {
        $this->rename('Production', 'Outsourcing');
    }

    public function down(): void {
        $this->rename('Outsourcing', 'Production');
    }

    private function rename(string $from, string $to): void {
        foreach (self::TABLES as $table) {
            if (!Schema::hasColumn($table, 'page_component')) continue;
            foreach (self::PAGES as $page) {
                DB::table($table)->where('page_component', "{$from}/{$page}")->update(['page_component' => "{$to}/{$page}"]);
            }
        }
        if (Schema::hasTable('system_menu')) {
            app(\MesCore\Menu\Services\MenuPermissionService::class)->bumpVersion();
        }
    }
};
