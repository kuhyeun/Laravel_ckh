<?php

namespace MesCore\Support;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * 바뀜 도장 ( 12-22 ) — 「바뀌었나?」만 가볍게 묻게 ( 웹소켓 대신 )
 *   무언가 바뀌면 touch() 로 캐시에 새 도장을 찍는다 → 화면은 도장만 물어 보고 다를 때만 진짜 데이터를 부른다
 *   도장 이름
 *     notice        : 모니터링 공지 · 긴급 공지 ( NoticeController 저장 · 띄우기 · 내리기 )
 *     n + 20자      : 그 사용자의 알림 ( NotificationService::send · 읽음 ) — 계정 번호를 앱 키로 HMAC ( 밖에서 남의 이름을 맞힐 수 없게 )
 *   묻는 곳 : GET /stamp/{이름} ( 세션 · 로그인 없이 — 물어도 세션이 늘어나지 않는다 · sessionActivity.js 규칙 )
 *            + 로그인한 요청의 응답 머리 X-Notify-Ver ( NotifyStampHeader — 일하는 중이면 요청을 늘리지 않고 바로 안다 )
 *   도장이 없으면 '0' ( 캐시를 비우면 다시 '0' → 화면은 바뀐 것으로 보고 한 번 새로 받는다 )
 *   DB 캐시면 업무 트랜잭션 안에서 찍은 도장은 그 트랜잭션과 같이 확정된다 ( 데이터보다 먼저 보이지 않는다 )
 */
class ChangeStamp {

    public const NOTICE = 'notice';
    public const PATTERN = 'notice|n[0-9a-f]{20}';

    public static function notifyKey(int $accountIdx): string {
        return 'n' . substr(hash_hmac('sha256', "notify:{$accountIdx}", (string) config('app.key')), 0, 20);
    }

    public static function get(string $name): string {
        try {
            return (string) (Cache::get(self::cacheKey($name)) ?? '0');
        } catch (\Throwable $e) {
            return '0';
        }
    }

    /** 새 도장 — 못 찍어도 업무는 그대로 ( 경고 로그만 · 화면은 다음 확인 때 ) */
    public static function touch(string $name): void {
        try {
            Cache::forever(self::cacheKey($name), base_convert((string) (int) (microtime(true) * 1000), 10, 36) . bin2hex(random_bytes(3)));
        } catch (\Throwable $e) {
            Log::warning("바뀜 도장을 찍지 못함 ( {$name} ) : " . $e->getMessage());
        }
    }

    /** @param int[] $accountIdxs 알림이 바뀐 사용자들 */
    public static function touchNotify(array $accountIdxs): void {
        foreach (array_unique($accountIdxs) as $idx) {
            self::touch(self::notifyKey((int) $idx));
        }
    }

    private static function cacheKey(string $name): string {
        return 'mes:stamp:' . DB::connection()->getDatabaseName() . ':' . $name;
    }
}
