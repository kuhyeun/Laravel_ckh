<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

// 외주관리를 최상위 메뉴로 ( 12-09 ) — 생산관리 아래 4005 → 최상위 14000 · 모듈 코드 Outsourcing · 생산관리 바로 다음
//   메뉴 행을 그대로 옮긴다 ( menu_idx 유지 → 권한 템플릿 · 사용자별 권한 유지 · 이름 · 주소 · 순서도 그대로 )
//   14000 이 이미 있으면( 메뉴관리에서 만든 외주관리 ) 그 메뉴를 쓰고 4005 의 권한만 옮긴 뒤 4005 를 지운다
//   새 설치는 아직 메뉴가 없으므로 지나간다 ( config/menus.php 로 만들어짐 )
return new class extends Migration {

    private const OLD = '4005';
    private const NEW = '14000';
    private const CODES = [
        '400505' => '14001',   // 외주 발주
        '400501' => '14002',   // 외주 출고
        '400502' => '14003',   // 외주 입고
        '400503' => '14004',   // 외주 품질검사
        '400504' => '14005',   // 외주 이력관리
    ];

    public function up(): void {
        if (!Schema::hasTable('system_menu')) return;
        $old = DB::table('system_menu')->where('menu_code', self::OLD)->first();
        if (!$old) return;

        $new = DB::table('system_menu')->where('menu_code', self::NEW)->first();
        if ($new && $new->module_code !== 'Outsourcing') {
            Log::warning('외주관리 메뉴 옮기기 건너뜀 : 메뉴 코드 ' . self::NEW . " 를 다른 메뉴( {$new->menu_name} )가 쓰고 있음");
            return;
        }

        DB::transaction(function () use ($old, $new) {
            $children = DB::table('system_menu')->where('parent_menu_code', self::OLD)->orderBy('menu_code')->get();

            $new ? $this->mergeInto($old, $new) : $this->moveToTop($old);

            foreach ($children as $c) {
                $code = $this->freeCode(self::CODES[$c->menu_code] ?? null);
                DB::table('system_menu')->where('menu_idx', $c->menu_idx)->update([
                    'menu_code' => $code, 'top_menu_code' => self::NEW, 'parent_menu_code' => self::NEW, 'menu_depth' => 2, 'module_code' => 'Outsourcing',
                ]);
                // 업체가 그 아래에 붙인 메뉴
                DB::table('system_menu')->where('parent_menu_code', $c->menu_code)->update([
                    'top_menu_code' => self::NEW, 'parent_menu_code' => $code, 'menu_depth' => 3, 'module_code' => 'Outsourcing',
                ]);
            }

            if ($new) DB::table('system_menu')->where('menu_idx', $old->menu_idx)->delete();   // 하위를 다 옮긴 빈 메뉴
        });

        app(\MesCore\Menu\Services\MenuPermissionService::class)->bumpVersion();
    }

    // 4005 → 최상위 14000 ( 레벨마다 생산관리 바로 다음 자리 )
    private function moveToTop(object $old): void {
        DB::table('system_menu')->where('menu_idx', $old->menu_idx)->update([
            'menu_code' => self::NEW, 'top_menu_code' => '****', 'parent_menu_code' => null, 'menu_depth' => 1,
            'module_code' => 'Outsourcing', 'menu_icon' => 'ArrowsRightLeftIcon',
        ]);
        $prod = DB::table('system_menu')->where('menu_code', '4000')->value('menu_idx');
        $tops = DB::table('system_menu')->whereNull('parent_menu_code')->where('menu_idx', '<>', $old->menu_idx)->pluck('menu_idx');
        foreach (DB::table('system_menu_option')->where('menu_idx', $prod)->get() as $o) {
            DB::table('system_menu_option')->whereIn('menu_idx', $tops)->where('menu_level', $o->menu_level)
                ->where('menu_sort', '>', $o->menu_sort)->increment('menu_sort');
            DB::table('system_menu_option')->where('menu_idx', $old->menu_idx)->where('menu_level', $o->menu_level)
                ->update(['menu_sort' => $o->menu_sort + 1]);
        }
    }

    // 이미 있는 14000 에 4005 의 권한을 옮긴다 ( 없는 것만 )
    private function mergeInto(object $old, object $new): void {
        if (!$new->menu_icon) {
            DB::table('system_menu')->where('menu_idx', $new->menu_idx)->update(['menu_icon' => 'ArrowsRightLeftIcon']);
        }
        foreach (['permission_template_menu' => 'template_idx', 'account_menu_permission' => 'account_idx'] as $table => $owner) {
            $has = DB::table($table)->where('menu_idx', $new->menu_idx)->pluck($owner);
            DB::table($table)->where('menu_idx', $old->menu_idx)->whereNotIn($owner, $has)->update(['menu_idx' => $new->menu_idx]);
        }
    }

    // 정해 둔 코드 — 없거나 이미 쓰고 있으면 14006 부터 빈 코드
    private function freeCode(?string $want): string {
        $used = fn ($code) => DB::table('system_menu')->where('menu_code', $code)->exists();
        if ($want && !$used($want)) return $want;
        for ($n = 14006; $used((string) $n); $n++);
        return (string) $n;
    }

    public function down(): void {
        // 되돌리지 않는다 ( 필요하면 메뉴관리에서 )
    }
};
