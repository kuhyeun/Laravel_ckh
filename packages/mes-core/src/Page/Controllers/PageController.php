<?php

namespace MesCore\Page\Controllers;

use MesCore\Http\Controller;
use MesCore\Auth\Middleware\HandlesUnauthenticated;
use MesCore\Menu\Models\Menu;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;

// 제네릭 페이지 렌더러: 매칭되는 라우트가 없을 때 url_path 로 메뉴를 찾아 page_component 를 렌더한다.
class PageController extends Controller {
    use HandlesUnauthenticated;

    public function show( Request $request ) {
        // 로그인 필요 → XHR/Inertia 는 401 ( 프론트가 안내 후 리다이렉트 )
        if( !Auth::check() ) {
            return $this->unauthenticated($request);
        }

        $path = '/' . ltrim( $request->path(), '/' );

        $menu = Menu::where( 'url_path', $path )
            ->where( 'is_use', 'Y' )
            ->first();

        // 메뉴가 없거나 렌더할 컴포넌트가 지정 안 됨 → 404
        if( !$menu || !$menu->page_component ) {
            abort( 404 );
        }

        // 메뉴 권한( menu.read ) — 사이드바에 안 보여도 URL 직접 접근 차단
        if( Gate::denies( 'menu.read', $menu->menu_code ) ) {
            abort( 403 );
        }

        // 컴포넌트 실제 존재 확인 ( 오타/미구현 → 404 → Error 페이지 )
        if( !$this->componentExists( $menu->page_component ) ) {
            abort( 404 );
        }

        return Inertia::render( $menu->page_component, [
            'menuCode' => $menu->menu_code,
            'readOnly' => ( $menu->read_only ?? 'N' ) === 'Y',   // 조회 전용 메뉴 ( 머리에 표시 — 쓰기 권한은 서버가 이미 끈다 )
            // 메뉴별 화면 옵션 ( JSON 객체 — 화면이 아는 키만 쓴다 · 잘못된 값은 빈 옵션 )
            'pageOptions' => is_array( $opts = json_decode( (string) $menu->page_options, true ) ) ? (object) $opts : (object) [],
        ] );
    }

    // src / mes-core 의 Pages 디렉토리에 해당 컴포넌트가 존재하는지 확인
    private function componentExists( string $component ): bool {
        // mes-core 화면 위치는 패키지 자기 자리에서 찾는다 ( 12-04 · 전에는 base_path('../packages/mes-core') — 개발 폴더 구조라
        //   운영 이미지( mes-core 가 vendor 안에 복사됨 )에서는 모든 화면이 404 였다 )
        $candidates = [
            resource_path( 'js/Pages/' . $component . '.vue' ),
            dirname( __DIR__, 3 ) . '/resources/js/Pages/' . $component . '.vue',
        ];

        foreach( $candidates as $file ) {
            if( is_file( $file ) ) {
                return true;
            }
        }

        return false;
    }
}
