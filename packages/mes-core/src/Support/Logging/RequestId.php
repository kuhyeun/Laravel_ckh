<?php

namespace MesCore\Support\Logging;

// 요청 번호 ( 12-03 ) — 요청마다 짧은 번호( r-8자리 )를 하나 만들어 모든 로그 줄( sql · error · app )에 붙이고 응답 머리( X-Request-Id )로 돌려준다
//   화면 오류 알림에 「오류 번호」로 보여 → 업체가 그 번호만 알려 주면 로그에서 그 요청의 SQL · 오류를 한 번에 찾는다
//   콘솔( artisan · 스케줄 )은 cli
class RequestId {

    public const HEADER = 'X-Request-Id';
    private const ATTR  = '_mes_request_id';

    public static function get(): string {
        if (app()->runningInConsole() && !app()->runningUnitTests()) {
            return 'cli';
        }
        try {
            $attrs = request()->attributes;
            $id = $attrs->get(self::ATTR);
            if (!$id) {
                $id = 'r-' . bin2hex(random_bytes(4));
                $attrs->set(self::ATTR, $id);
            }
            return $id;
        } catch (\Throwable $e) {
            return '-';
        }
    }
}
