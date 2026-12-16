<?php

namespace MesCore\Http;

use Illuminate\Http\Request;
use Inertia\Middleware;
use Illuminate\Support\Facades\Auth;
use MesCore\Auth\Models\User;
use MesCore\Basic\Models\SystemConfig;
use MesCore\Menu\Services\MenuPermissionService;

class HandleInertiaRequests extends Middleware {

    public function __construct(private MenuPermissionService $menuPermissionService) {}

    public function share(Request $request): array {
        $payload = $this->getMenuPayload();

        return array_merge(parent::share($request), [
            'appName' => config( 'app.name' ),
            'auth' => [
                'user' => Auth::check() ? [
                    'account_idx' => Auth::user()->account_idx,
                    'user_id'     => Auth::user()->user_id,
                    'user_level'  => Auth::user()->user_level,
                    'user_name'   => Auth::user()->user_name
                ] : null,
            ],
            // 상단 로그인 정보 창의 사번 · 부서 · 직급 ( 12-08 · 화면을 그릴 때만 읽는다 )
            'myProfile'   => fn () => Auth::check() ? $this->myProfile() : null,
            // 세션 유효시간( 분 ) — 화면이 마지막 요청 + 이 시간으로 만료를 미리 안내한다 ( SessionWatcher )
            'session'     => Auth::check() ? ['lifetime' => (int) config('session.lifetime')] : null,
            'userMenu'    => $payload['menus'],
            'adminMenu'   => $payload['adminMenus'] ?? [],
            'permissions' => $payload['permissions'],
            // 화면 파일 이름표 ( DevSourceTag ) — 시스템 계정( 레벨 0 )에게만 · 시스템 설정 Common.dev_source_tag ( 11-25 )
            // 공정 순번에서 원자재출고 자리 문자 ( 시스템 설정 production.rm_out_seq_label · 11-26 — 작업지시 공정 줄 편집 중 순번 )
            'rmOutSeq'    => Auth::check() ? \MesCore\Support\OpSeq::rmLabel() : 'M',
            // 품목 표시 순서 · 모양 ( 시스템 설정 Common.item_label_format · 12-16 — Utils/format.js itemLabel )
            'itemLabelFormat' => Auth::check() ? \MesCore\Support\ItemLabel::format() : \MesCore\Support\ItemLabel::DEFAULT,
            'devSourceTag' => Auth::check() && (int) Auth::user()->user_level === 0
                && SystemConfig::get('Common', 'dev_source_tag', 'Y') !== 'N',
            // 자사 정보 ( 11-27 · 자사정보관리 상호 · 로고 ) — 상단 제목 · 모니터링 머리 / 상호가 없으면 화면이 'MES'
            'company'     => Auth::check() ? $this->company() : null,
            // 삭제한 사용자 이름( 「홍길동 (삭제)」 ) — 화면 어디서든 이 글자를 빨간색으로 ( useDeletedUserMark · 12-01 )
            'deletedUserNames' => Auth::check() ? \MesCore\Auth\Models\User::deletedNames() : [],
            // 검색바 기간 기본값 ( 12-04 · 전에는 검색바가 처음 뜰 때 /common/search-defaults 를 따로 물었고 목록 조회가 그걸 기다렸다 )
            'searchDefaults' => Auth::check() ? \MesCore\Basic\Controllers\SearchDefaultsController::values(app(\MesCore\Basic\Services\PolicyService::class)) : null,
        ]);
    }

    // 상호 · 로고 주소( 바뀌면 주소도 바뀌게 ?v=수정시각 — 로그인한 누구나 common.companyLogo ) · 못 읽으면 비운다
    private function company(): array {
        try {
            $name = trim((string) app(\MesCore\Basic\Services\PolicyService::class)->get('company.name'));
            $ver  = app(\MesCore\Config\Services\SiteConfigService::class)->imageVersion('logo');
            return ['name' => $name !== '' ? $name : null, 'logo' => $ver ? route('common.companyLogo', ['v' => $ver], false) : null];
        } catch (\Throwable $e) {
            return ['name' => null, 'logo' => null];
        }
    }

    // 사번 · 부서 · 직급 ( 사용자관리 · 부서 · 직급은 공통코드 이름 )
    private function myProfile(): array {
        $u     = Auth::user();
        $names = !$u->dept_code && !$u->position_code ? collect() : \Illuminate\Support\Facades\DB::table('system_code')
            ->where(fn ($q) => $q->where('system_code_group_key', 'DEPT')->where('system_code_key', $u->dept_code))
            ->orWhere(fn ($q) => $q->where('system_code_group_key', 'POSITION')->where('system_code_key', $u->position_code))
            ->pluck('system_code_name', 'system_code_group_key');
        return ['emp_no' => $u->emp_no, 'dept_name' => $names->get('DEPT'), 'position_name' => $names->get('POSITION')];
    }

    private function getMenuPayload(): array {
        if (!Auth::check()) {
            return [
                'menus'       => [],
                'adminMenus'  => [],
                'permissions' => [],
            ];
        }

        /** @var User $user */
        $user = Auth::user();
        return $this->menuPermissionService->getForUser($user);
    }
}
