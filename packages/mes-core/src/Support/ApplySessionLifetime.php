<?php

namespace MesCore\Support;

use Closure;
use Illuminate\Http\Request;
use MesCore\Basic\Services\PolicyService;
use Symfony\Component\HttpFoundation\Response;

/**
 * 로그인 유지 시간 ( 12-22 · 시스템 설정 「인증」 auth.session_minutes ) — web 묶음 맨 앞 ( 세션 시작 전 · CoreServiceProvider )
 *   값이 있으면 이 요청의 세션 만료( session.lifetime · 분 )로 쓴다 → 세션 파일 · 쿠키 만료 · 화면 만료 안내( HandleInertiaRequests → SessionWatcher )가 같이 따른다
 *   비우면 .env SESSION_LIFETIME 그대로 · 10분 ~ 10080분( 7일 ) 밖이면 그 안으로 맞춘다
 *   설정은 캐시에서 읽는다 ( PolicyService ) · 못 읽으면( 설치 직후 등 ) 그대로
 *   저장하면 다음 요청부터 — 재시작 필요 없음
 */
class ApplySessionLifetime {

    public const MIN = 10;
    public const MAX = 10080;

    public function __construct(private PolicyService $policy) {}

    public function handle(Request $request, Closure $next): Response {
        try {
            $min = $this->policy->get('auth.session_minutes');
            if ($min !== null) {
                config(['session.lifetime' => max(self::MIN, min(self::MAX, (int) $min))]);
            }
        } catch (\Throwable $e) {
            // 설정이 아직 없음 — .env 값 그대로
        }
        return $next($request);
    }
}
