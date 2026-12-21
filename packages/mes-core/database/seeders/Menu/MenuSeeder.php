<?php

namespace MesCore\Database\Seeders\Menu;

use MesCore\Menu\Models\Menu;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Log;
use MesCore\Database\Seeders\SeedDefinitions;

// 메뉴는 없을 때만 만든다 ( 처음 설치 · Core 업데이트로 늘어난 메뉴 )
//   이미 있는 메뉴( menu_code 기준 )는 이름 · 정렬 · 사용 · 표시 · 레벨 옵션을 건드리지 않는다 → 업체가 메뉴관리에서 바꾼 값이 기준
//   화면에 딸린 값( 경로 · 화면 옵션 · 조회 전용 )만 menus.php 대로 맞춘다 ( 12-18 — 개발 PC 메뉴관리 [menus.php 반영] 으로 Core 가 바꾼 것을 업데이트로 받는다 )
//     화면이 비어 있던 메뉴( 「미개발」 자리 )는 화면까지 붙인다 · 화면이 다르면( 업체가 같은 코드로 만든 메뉴 ) 건드리지 않고 경고
//     이름을 바꾸거나 화면을 다른 화면으로 바꾸는 것은 지금처럼 migration 으로
//   지운 Core 메뉴( menus_retired.php )는 미사용( is_use N )으로 — 화면이 같은 메뉴만 · 지우지는 않는다
//   새 메뉴의 값은 menus.php 그대로 : url_path · page_component ( 없으면 페이지 없는 메뉴 ) · page_options · is_use · is_display ( 없으면 Y ) · read_only ( 없으면 N )
//   형제 메뉴의 정렬 = menus.php 배열 순서 ( 11-09 — 전에는 메뉴 코드 순 )
class MenuSeeder extends Seeder {

    // 이미 있는 메뉴를 고쳤나 ( 끝에 권한 캐시를 지운다 )
    private bool $touched = false;

    public function run(): void {
        // Core 목록 + 업체 목록 ( SeedDefinitions )
        foreach( SeedDefinitions::menus() as $topMenuData ) {
            // 업체 메뉴를 이미 있는 메뉴 아래에 붙일 때 : 'parent_menu_code' => '3000'
            if( !empty( $topMenuData['parent_menu_code'] ) ) {
                $parent = Menu::where( 'menu_code', $topMenuData['parent_menu_code'] )->first( [ 'menu_code', 'top_menu_code', 'menu_depth' ] );
                if( !$parent ) {
                    $msg = "상위 메뉴 없음 : {$topMenuData['menu_code']} '{$topMenuData['menu_name']}' 의 parent_menu_code {$topMenuData['parent_menu_code']} 가 없어 만들지 못함";
                    Log::warning( $msg );
                    $this->command?->warn( $msg );
                    continue;
                }
                $top = $parent->top_menu_code === '****' ? $parent->menu_code : $parent->top_menu_code;
                $this->seedMenu( $topMenuData, $top, $parent->menu_code, $parent->menu_depth + 1 );
                continue;
            }
            $this->seedMenu( $topMenuData, $topMenuData['menu_code'] );
        }

        $this->retire();
        // 모듈 사용 ( 시스템 설정 > 모듈 · 12-21 ) : 처음 보는 모듈은 config/mes.php modules 기준으로 켜고 끈다 ( 업데이트로 온 새 모듈이 업체 서버에서 저절로 켜지지 않게 )
        \MesCore\Menu\Services\ModuleService::fillMissing();
        if( $this->touched ) {
            app( \MesCore\Menu\Services\MenuPermissionService::class )->bumpVersion();
        }
    }

    // 지운 Core 메뉴 → 미사용 ( 12-18 · 같은 코드가 아직 정의에 있으면 다시 만든 것이라 건너뜀 )
    private function retire(): void {
        $defined = array_flip( $this->codesOf( SeedDefinitions::menus() ) );
        foreach( SeedDefinitions::retiredMenus() as $code => $info ) {
            $code = (string) $code;
            if( isset( $defined[$code] ) ) {
                continue;
            }
            $n = Menu::where( 'menu_code', $code )->where( 'is_use', 'Y' )
                ->where( fn( $q ) => ( $info[1] ?? null ) === null ? $q->whereNull( 'page_component' ) : $q->where( 'page_component', $info[1] ) )
                ->update( [ 'is_use' => 'N' ] );
            if( $n ) {
                $this->touched = true;
                $this->command?->info( "지운 메뉴 미사용 : {$code} " . ( $info[0] ?? '' ) );
            }
        }
    }

    private function codesOf( array $list ): array {
        $out = [];
        foreach( $list as $m ) {
            $out[] = (string) $m['menu_code'];
            if( !empty( $m['children'] ) ) {
                array_push( $out, ...$this->codesOf( $m['children'] ) );
            }
        }
        return $out;
    }

    // 이미 있는 메뉴의 화면에 딸린 값을 menus.php 대로 ( 12-18 ) — 화면이 비었거나 같을 때만
    private function syncScreen( Menu $existing, array $menuData ): void {
        if( empty( $menuData['page_component'] ) || ( $existing->page_component !== null && $existing->page_component !== $menuData['page_component'] ) ) {
            return;
        }
        $want = [
            'url_path'       => $menuData['url_path'] ?? null,
            'page_component' => $menuData['page_component'],
            'page_options'   => $menuData['page_options'] ?? null,
            'read_only'      => $menuData['read_only'] ?? 'N',
        ];
        $diff = [];
        foreach( $want as $k => $v ) {
            $cur = $existing->$k;
            $same = $k === 'page_options' && is_string( $cur ) && is_string( $v ) ? json_decode( $cur, true ) == json_decode( $v, true ) : (string) $cur === (string) $v;
            if( !$same ) {
                $diff[$k] = $v;
            }
        }
        if( $diff ) {
            Menu::whereKey( $existing->menu_idx )->update( $diff );
            $this->touched = true;
            $this->command?->info( "메뉴 화면 값 맞춤 : {$menuData['menu_code']} " . implode( ' · ', array_keys( $diff ) ) );
        }
    }

    private function seedMenu( Array $menuData, String $topMenuCode, String $parentMenuCode = "", int $depth = 1 ): void {
        $existing = Menu::where( 'menu_code', $menuData['menu_code'] )->first( [ 'menu_idx', 'menu_name', 'url_path', 'page_component', 'page_options', 'read_only' ] );

        // 같은 코드가 다른 화면이면 = 업체에서 만든 메뉴와 코드가 겹침 → 이 메뉴는 만들어지지 않으므로 알린다 ( 화면이 빈 「미개발」 자리는 겹침이 아님 — 화면을 붙인다 )
        if( $existing && !empty( $menuData['page_component'] ) && $existing->page_component !== null && $existing->page_component !== $menuData['page_component'] ) {
            $msg = "메뉴 코드 겹침 : {$menuData['menu_code']} = 이미 있는 '{$existing->menu_name}'( " . ( $existing->page_component ?? '페이지 없음' )
                 . " ) → '{$menuData['menu_name']}'( {$menuData['page_component']} ) 를 만들지 못함. 기존 메뉴의 코드를 메뉴관리에서 바꾼 뒤 다시 실행";
            Log::warning( $msg );
            $this->command?->warn( $msg );
        }

        if( $existing ) {
            $this->syncScreen( $existing, $menuData );
        }

        if( !$existing ) {
            $menu = Menu::create( [
                'menu_code' => $menuData['menu_code'],
                'top_menu_code' => $depth == 1 ? '****': $topMenuCode,
                'parent_menu_code' => $depth == 1 ? null : $parentMenuCode,
                'menu_name' => $menuData['menu_name'],
                'menu_icon' => $menuData['menu_icon'],
                'menu_depth' => $depth,
                'module_code' => $menuData['module_code'] ?? '',
                // 기능 스위치가 꺼지면 메뉴 미표시 ( system_config feature.* )
                'feature_key' => $menuData['feature_key'] ?? null,
                'menu_route_name' => null,   // 쓰지 않음 ( 12-01 · 화면은 url_path → page_component )
                'url_path' => $menuData['url_path'] ?? null,
                'page_component' => $menuData['page_component'] ?? null,
                'page_options' => $menuData['page_options'] ?? null,
                // 아직 쓰지 않는 메뉴( 미개발 등 )는 menus.php 에 is_use / is_display => 'N'
                'is_use' => $menuData['is_use'] ?? 'Y',
                'is_display' => $menuData['is_display'] ?? 'Y',
                // 조회 전용 화면 ( 이력 등 — 쓰기 · 삭제 권한을 보지 않음 )
                'read_only' => $menuData['read_only'] ?? 'N',
                'remark' => $menuData['remark'] ?? null,
                // 레벨 1 이하( 0 시스템 · 1 관리자 )까지만 노출되는 메뉴 = 관리자 메뉴
                //   관리자 전용이어도 사용자 메뉴 쪽에 두려면 menus.php 에 'is_admin' => 'N' ( 예: 사용자관리 )
                'is_admin' => $menuData['is_admin'] ?? ( $menuData['menu_level'] <= 1 ? 'Y' : 'N' ),
                'create_account_idx' => 1
            ] );

            // 레벨 옵션을 상한(cap)으로 쓰는 메뉴 = 일반 사용자( 레벨 10 · 99 )에게 열린 메뉴
            $this->seedMenuOptions( $menu, $menuData['menu_level'], $menuData['menu_level'] > 1, $menuData['level_perms'] ?? [] );
        }

        // 기존 메뉴 아래에 새로 생긴 하위 메뉴도 만든다
        if( !empty( $menuData['children'] ) ) {
            foreach( $menuData['children'] as $childMenuData ) {
                $this->seedMenu( $childMenuData, $topMenuCode, $menuData['menu_code'], $depth + 1 );
            }
        }
    }

    // $levelPerms : 신규 행의 레벨별 초기 권한 중 기본과 다른 것 ( 예: [ 1 => [ 'can_write' => 'Y' ] ] )
    //   기본 — 레벨 0 · 사용자 메뉴 = 전부 Y / 관리자 메뉴 = 읽기만 ( 컬럼 기본값 )
    private function seedMenuOptions( Menu $menu, int $menuLevel, bool $isUserMenu, array $levelPerms = [] ): void {
        foreach( [ 0, 1, 10, 99 ] as $level ) {
            if( $level > $menuLevel ) {
                continue;
            }

            // 사용자 메뉴의 레벨 옵션 = 상한(cap) → 전부 Y. 실제 권한은 템플릿/개인 지정으로 부여
            // 레벨 0( 시스템 )은 관리자 메뉴여도 항상 전부 Y
            $base = ( $isUserMenu || $level === 0 )
                ? [ 'can_read' => 'Y', 'can_write' => 'Y', 'can_delete' => 'Y' ]
                : [ 'can_read' => 'Y', 'can_write' => 'N', 'can_delete' => 'N' ];
            $perms = array_merge( $base, $levelPerms[$level] ?? [] );

            $menu->menuOptions()->create( array_merge( $perms, [
                'menu_level'         => $level,
                'menu_sort'          => Menu::nextSort( $menu->parent_menu_code, $level, $menu->menu_idx ),
                'create_account_idx' => 1,
            ] ) );
        }
    }
}
