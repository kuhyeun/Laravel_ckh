<?php

namespace MesCore\Support;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * 알림 도장을 응답 머리에 ( 12-22 · web 묶음 — CoreServiceProvider ) — X-Notify-Ver
 *   일하는 중( 저장 · 조회 요청 )이면 종이 따로 묻지 않아도 새 알림을 바로 안다 ( NotificationBell 이 응답마다 견준다 )
 *   로그인한 요청만 · 캐시 한 번 읽기
 */
class NotifyStampHeader {

    public function handle(Request $request, Closure $next): Response {
        $response = $next($request);
        if ($id = Auth::id()) {
            $response->headers->set('X-Notify-Ver', ChangeStamp::get(ChangeStamp::notifyKey((int) $id)));
        }
        return $response;
    }
}
