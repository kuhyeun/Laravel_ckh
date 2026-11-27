<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// 기타 설정 메뉴 ( 11-27 ) — LOT규칙관리( 1011 ) · 라벨 양식( 1017 ) · 문서 양식( 1018 )을 「기타 설정」( 1020 ) 탭 하나로
//   ① 1020 이 없으면 만든다 ( 자리 · 정렬은 문서 양식 자리 — 없으면 공지사항 뒤 )
//   ② 권한을 옮긴다 : 레벨 옵션 · 권한 템플릿 · 사용자별 권한 — 세 메뉴 중 하나라도 Y 면 Y ( 쓰던 사람이 못 쓰게 되지 않게 )
//   ③ 세 메뉴를 지운다 ( 권한 행은 같이 지워진다 — cascade ) → 앞으로 권한은 「기타 설정」 하나로만
//   메뉴 캐시 버전을 올린다 ( 다음 요청부터 새 메뉴 )
return new class extends Migration {

    private const OLD = ['1011', '1017', '1018'];
    private const NEW = '1020';

    public function up(): void {
        $old = DB::table('system_menu')->whereIn('menu_code', self::OLD)->get();
        $now = now()->format('Y-m-d H:i:s');

        $newIdx = DB::table('system_menu')->where('menu_code', self::NEW)->value('menu_idx');
        if (!$newIdx) {
            $base = $old->firstWhere('menu_code', '1018') ?? DB::table('system_menu')->where('menu_code', '1019')->first();
            if (!$base) return;   // 기준정보관리 메뉴가 없는 설치
            $newIdx = DB::table('system_menu')->insertGetId([
                'menu_code' => self::NEW, 'top_menu_code' => $base->top_menu_code, 'parent_menu_code' => $base->parent_menu_code,
                'menu_name' => '기타 설정', 'menu_icon' => null, 'menu_depth' => $base->menu_depth, 'module_code' => 'Config',
                'feature_key' => null, 'menu_route_name' => '', 'url_path' => '/config/etc', 'page_component' => 'Config/EtcSetting',
                'page_options' => null, 'is_use' => 'Y', 'is_display' => 'Y', 'is_admin' => 'N', 'read_only' => 'N',
                'create_account_idx' => 0, 'create_datetime' => $now,
            ]);
        }

        $oldIdxs = $old->pluck('menu_idx')->all();
        if ($oldIdxs) {
            $or = fn ($rows, string $col) => $rows->contains(fn ($r) => $r->{$col} === 'Y') ? 'Y' : 'N';

            // 레벨 옵션 ( 레벨마다 ) — 정렬은 그 레벨에서 가장 앞 자리
            foreach (DB::table('system_menu_option')->whereIn('menu_idx', $oldIdxs)->get()->groupBy('menu_level') as $level => $rows) {
                if (DB::table('system_menu_option')->where('menu_idx', $newIdx)->where('menu_level', $level)->exists()) continue;
                DB::table('system_menu_option')->insert([
                    'menu_idx' => $newIdx, 'menu_level' => $level, 'menu_sort' => $rows->min('menu_sort'),
                    'can_read' => $or($rows, 'can_read'), 'can_write' => $or($rows, 'can_write'), 'can_delete' => $or($rows, 'can_delete'),
                ] + $this->stamp('system_menu_option', $now));
            }
            // 권한 템플릿
            foreach (DB::table('permission_template_menu')->whereIn('menu_idx', $oldIdxs)->get()->groupBy('template_idx') as $tpl => $rows) {
                if (DB::table('permission_template_menu')->where('menu_idx', $newIdx)->where('template_idx', $tpl)->exists()) continue;
                DB::table('permission_template_menu')->insert([
                    'template_idx' => $tpl, 'menu_idx' => $newIdx,
                    'can_read' => $or($rows, 'can_read'), 'can_write' => $or($rows, 'can_write'), 'can_delete' => $or($rows, 'can_delete'),
                ] + $this->stamp('permission_template_menu', $now));
            }
            // 사용자별 권한
            foreach (DB::table('account_menu_permission')->whereIn('menu_idx', $oldIdxs)->get()->groupBy('account_idx') as $acc => $rows) {
                if (DB::table('account_menu_permission')->where('menu_idx', $newIdx)->where('account_idx', $acc)->exists()) continue;
                DB::table('account_menu_permission')->insert([
                    'account_idx' => $acc, 'menu_idx' => $newIdx,
                    'can_read' => $or($rows, 'can_read'), 'can_write' => $or($rows, 'can_write'), 'can_delete' => $or($rows, 'can_delete'),
                ] + $this->stamp('account_menu_permission', $now));
            }

            DB::table('system_menu')->whereIn('menu_idx', $oldIdxs)->delete();
        }

        if (class_exists(\MesCore\Menu\Services\MenuPermissionService::class)) {
            app(\MesCore\Menu\Services\MenuPermissionService::class)->bumpVersion();
        }
    }

    // 표에 있는 등록 칸만 채운다
    private function stamp(string $table, string $now): array {
        $cols = \Illuminate\Support\Facades\Schema::getColumnListing($table);
        return array_intersect_key(['create_account_idx' => 0, 'create_datetime' => $now], array_flip($cols));
    }

    public function down(): void {
        // 지운 세 메뉴는 config/menus.php 에서 빠졌으므로 되살리지 않는다 ( 필요하면 메뉴관리에서 )
    }
};
