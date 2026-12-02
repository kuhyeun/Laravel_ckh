<?php

namespace MesCore\Support;

use DateTimeInterface;

/**
 * 모델 날짜를 JSON 으로 내보낼 때 앱 시간대( Asia/Seoul ) 그대로 ( 12-02 )
 *   Laravel 기본 serializeDate 는 UTC ISO( 2026-12-01T06:16:09.000000Z )로 바꿔 내보낸다
 *   → 글자를 잘라 보이는 화면( 가입일 · 수정일 등 )이 9 시간 이르게 보였다
 *   → 오프셋을 붙인 KST ISO( 2026-12-01T15:16:09+09:00 ) : 잘라 보여도 맞고 new Date() 로 읽어도 같은 순간
 * DB 저장은 원래 KST ( 연결 timezone +09:00 · 앱 timezone Asia/Seoul ) — 내보내기만 바꾼다
 */
trait SerializesLocalDate {
    protected function serializeDate(DateTimeInterface $date): string {
        return \Illuminate\Support\Carbon::instance($date)->setTimezone(config('app.timezone'))->format('Y-m-d\TH:i:sP');
    }
}
