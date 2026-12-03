<?php

namespace MesCore\Support;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Vite;

/**
 * 개발 서버가 꺼졌는데 public/hot 이 남아 하얀 화면이 되던 것 ( 12-03 )
 *   @vite 는 public/hot 이 있으면 그 주소( npm run dev )에서 화면 코드를 받는다 — 윈도우에서 터미널을 그냥 닫으면 hot 이 안 지워져
 *   꺼진 개발 서버를 보다가 아무것도 못 받아 로그인 뒤 화면이 하얗게 됐다
 *   → hot 이 있으면 그 주소에 잠깐 붙어 본다 · 안 붙으면 hot 을 무시하고 빌드 결과물( public/build )로
 *   - 개발 환경( APP_ENV=local )의 웹 요청만 ( 운영에는 hot 이 없어야 정상 · 콘솔 명령은 상관없음 )
 *   - 결과를 10초 기억 ( 꺼져 있을 때 붙어 보는 데 0.3초 — 페이지마다 느려지지 않게 ) · 키에 hot 의 내용 · 시각 → 개발 서버를 다시 켜면 바로 다시 본다
 *   - 개발 서버가 꺼진 동안은 마지막으로 npm run build 한 화면이 보인다
 */
class ViteHotGuard {

    private const TIMEOUT_SEC = 0.3;
    private const REMEMBER_SEC = 10;

    public static function apply(): void {
        if (app()->runningInConsole() || !app()->environment('local')) {
            return;
        }
        $hot = public_path('hot');
        if (!is_file($hot)) {
            return;
        }
        $url = trim((string) @file_get_contents($hot));
        $key = 'mes:vite-hot:' . md5($url . '|' . @filemtime($hot));
        try {
            $alive = Cache::remember($key, self::REMEMBER_SEC, fn () => self::reachable($url) ? 1 : 0);
        } catch (\Throwable $e) {
            $alive = self::reachable($url) ? 1 : 0;   // 캐시를 못 쓰면 그냥 매번 본다
        }
        if (!$alive) {
            // 없는 파일을 hot 으로 가리키면 @vite 가 빌드 결과물을 쓴다
            Vite::useHotFile(storage_path('framework/vite.hot.off'));
        }
    }

    private static function reachable(string $url): bool {
        $p = parse_url($url);
        if (empty($p['host'])) return false;
        $port = $p['port'] ?? (($p['scheme'] ?? 'http') === 'https' ? 443 : 80);
        $fp = @fsockopen($p['host'], (int) $port, $errno, $errstr, self::TIMEOUT_SEC);
        if ($fp) {
            fclose($fp);
            return true;
        }
        return false;
    }
}
