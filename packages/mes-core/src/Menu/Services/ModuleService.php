<?php

namespace MesCore\Menu\Services;

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 모듈 사용 ( 12-21 · 시스템 설정 > 모듈 ) — 표 system_module
 *   모듈 = 최상위 메뉴의 module_code ( 켜고 끄는 단위 ) · 끄면 그 모듈의 메뉴가 왼쪽 메뉴 · 메뉴 권한에서 빠진다 → 화면 · API 도 MenuAuth 가 막는다
 *   Config( 기준정보 ) · Basic( 설정 )은 늘 켜짐 · Debug 는 디버그 모드에서만
 *   줄이 없는 모듈 = config/mes.php modules 에 있으면 켜짐 ( 새 설치 기본값 ) — 줄은 이렇게 채운다
 *     migration · 메뉴 시더 ( 설치 · 업데이트 ) : 빠진 모듈을 mes.php 기준으로 ( 업데이트로 새 모듈 메뉴가 와도 업체 서버에서 저절로 켜지지 않는다 )
 *     메뉴관리에서 메뉴를 만들거나 모듈 코드를 바꾸면 : 그 모듈이 처음이면 켜짐 ( 새 최상위 메뉴가 바로 보인다 )
 *   데이터는 지우지 않는다 — 다시 켜면 그대로
 *   라우트는 모듈과 상관없이 늘 읽는다 ( 운영은 라우트를 캐시해 설정으로 빼면 재시작이 필요 ) — 막는 것은 메뉴 권한
 */
class ModuleService {

    public const ALWAYS = ['Config', 'Basic'];

    // 이 모듈이 켜져 있어야 제대로 동작하는 모듈 ( 끌 때 경고 · 막지 않음 ) — CoreServiceProvider::MODULE_ROUTES 주석
    public const NEEDS = [
        'Production'  => ['Material'],
        'Quality'     => ['Material'],
        'Product'     => ['Material'],
        'Label'       => ['Material'],
        'Equip'       => ['Material'],
        'Outsourcing' => ['Production'],
        'Shipment'    => ['Order', 'Material'],
    ];

    // 한 요청 안에서 한 번만 읽는다
    private static ?array $memo = null;

    /** 켜진 모듈 코드 ( 늘 켜진 것 포함 · 디버그면 Debug ) */
    public function active(): array {
        if (self::$memo === null) {
            $base  = config('mes.modules', []);
            $saved = Schema::hasTable('system_module') ? DB::table('system_module')->pluck('is_use', 'module_code')->all() : [];
            $on    = array_keys(array_filter($saved, fn ($v) => $v === 'Y'));
            $rest  = array_filter($base, fn ($m) => !array_key_exists($m, $saved));
            self::$memo = array_values(array_unique(array_merge(self::ALWAYS, $on, $rest)));
        }
        return config('app.debug') ? array_merge(self::$memo, ['Debug']) : self::$memo;
    }

    /** 다시 읽게 ( 한 프로세스에서 모듈을 바꿀 때 — 시연 DB 만들기 12-22 ) */
    public static function forget(): void {
        self::$memo = null;
    }

    public function isOn(string $module): bool {
        return in_array($module, $this->active(), true);
    }

    /** 화면 목록 — 최상위 메뉴 순서 · 늘 켜진 모듈은 맨 앞 */
    public function list(): array {
        $saved = DB::table('system_module')->get()->keyBy('module_code');
        $menus = DB::table('system_menu')->where('module_code', '!=', '')->whereNotNull('module_code')->where('module_code', '!=', 'Debug')
            ->groupBy('module_code')->selectRaw('module_code, COUNT(*) AS n')->pluck('n', 'module_code');
        $tops  = DB::table('system_menu as m')->leftJoin('system_menu_option as o', fn ($j) => $j->on('o.menu_idx', '=', 'm.menu_idx')->where('o.menu_level', 0))
            ->where('m.menu_depth', 1)->where('m.module_code', '!=', 'Debug')->orderBy('o.menu_sort')->orderBy('m.menu_code')
            ->get(['m.module_code', 'm.menu_name', 'm.is_use']);
        $users = DB::table('account_member')->whereIn('account_idx', $saved->pluck('update_account_idx')->filter()->unique())->pluck('user_name', 'account_idx');
        $out = [];
        foreach ($tops->groupBy('module_code') as $code => $rows) {
            $s = $saved->get($code);
            $out[] = [
                'module_code' => $code,
                'menu_name'   => $rows->pluck('menu_name')->unique()->join(' · '),
                'menu_count'  => (int) ($menus[$code] ?? 0),
                'always'      => in_array($code, self::ALWAYS, true),
                'is_use'      => in_array($code, self::ALWAYS, true) || ($s ? $s->is_use === 'Y' : in_array($code, config('mes.modules', []), true)),
                'needs'       => self::NEEDS[$code] ?? [],
                'updated_by'  => $s?->update_account_idx ? ($users[$s->update_account_idx] ?? null) : null,
                'updated_at'  => $s?->update_datetime ? substr((string) $s->update_datetime, 0, 16) : null,
            ];
        }
        usort($out, fn ($a, $b) => $b['always'] <=> $a['always']);
        return $out;
    }

    /** 저장 — [ 모듈 코드 => true / false ] · 바뀐 수 */
    public function save(array $states): int {
        $n = 0;
        $known = collect($this->list())->keyBy('module_code');
        DB::transaction(function () use ($states, $known, &$n) {
            foreach ($states as $code => $on) {
                $m = $known->get($code);
                if (!$m || $m['always'] || $m['is_use'] === (bool) $on) continue;
                DB::table('system_module')->updateOrInsert(['module_code' => $code],
                    ['is_use' => $on ? 'Y' : 'N', 'update_account_idx' => Auth::id(), 'update_datetime' => now()]);
                $n++;
            }
        });
        self::$memo = null;
        if ($n) app(MenuPermissionService::class)->bumpVersion();
        return $n;
    }

    // 메뉴관리에서 만든 · 바꾼 메뉴의 모듈이 처음이면 켜짐으로 ( 새 최상위 메뉴가 바로 보이게 )
    public static function registerNew(?string $module): void {
        if (!$module || in_array($module, array_merge(self::ALWAYS, ['Debug']), true) || !Schema::hasTable('system_module')) return;
        if (!DB::table('system_module')->where('module_code', $module)->exists()) {
            DB::table('system_module')->insert(['module_code' => $module, 'is_use' => 'Y', 'update_account_idx' => Auth::id(), 'update_datetime' => now()]);
            self::$memo = null;
        }
    }

    // 줄이 없는 모듈을 mes.php 기준으로 채운다 ( migration · 메뉴 시더 )
    public static function fillMissing(): void {
        if (!Schema::hasTable('system_module') || !Schema::hasTable('system_menu')) return;
        $have = DB::table('system_module')->pluck('module_code')->all();
        $base = config('mes.modules', []);
        $new  = DB::table('system_menu')->whereNotNull('module_code')->where('module_code', '!=', '')->distinct()->pluck('module_code')
            ->reject(fn ($m) => in_array($m, array_merge(self::ALWAYS, ['Debug'], $have), true))
            ->map(fn ($m) => ['module_code' => $m, 'is_use' => in_array($m, $base, true) ? 'Y' : 'N'])->values()->all();
        if ($new) {
            DB::table('system_module')->insert($new);
            self::$memo = null;
        }
    }
}
