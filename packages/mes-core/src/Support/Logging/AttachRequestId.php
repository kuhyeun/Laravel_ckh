<?php

namespace MesCore\Support\Logging;

use Closure;
use Illuminate\Http\Request;

// 응답 머리에 요청 번호 ( 12-03 · RequestId ) — 오류 응답에도 붙는다 ( 화면 오류 알림의 「오류 번호」 )
class AttachRequestId {

    public function handle(Request $request, Closure $next) {
        $response = $next($request);
        $response->headers->set(RequestId::HEADER, RequestId::get());
        return $response;
    }
}
