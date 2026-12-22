<?php

namespace MesCore\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use MesCore\Basic\Services\ActivityArchiveService;

/**
 * 매일 정리 ( 12-22 ) — 매일 03:30 스케줄러가 부른다 ( CoreServiceProvider · 서버 cron 에 schedule:run 한 줄 필요 )
 *
 *   php artisan mes:prune            정리
 *   php artisan mes:prune --dry-run  지울 건수만 본다
 *
 *   1. 캐시( DB 캐시일 때 ) : 만료된 줄 — 메뉴 · 권한 캐시는 버전이 바뀌면 옛 키를 다시 읽지 않아 저절로 지워지지 않는다
 *   2. 활동 로그 : 보관 기간이 지난 줄 → 달별 압축 파일 → 삭제 ( ActivityArchiveService · 시스템 설정 「활동 로그」 )
 */
class PruneCommand extends Command {

    protected $signature = 'mes:prune {--dry-run : 지울 건수만 보여 준다}';

    protected $description = '만료된 캐시와 보관 기간이 지난 활동 로그를 정리한다 ( 활동 로그는 지우기 전에 백업 )';

    public function handle(ActivityArchiveService $archive): int {
        $dry = (bool) $this->option('dry-run');

        // 1. 캐시
        if (config('cache.default') === 'database') {
            $conn  = DB::connection(config('cache.stores.database.connection'));
            $now   = time();
            foreach ([config('cache.stores.database.table') ?: 'cache', config('cache.stores.database.lock_table') ?: 'cache_locks'] as $table) {
                $q = $conn->table($table)->where('expiration', '<', $now);
                $n = $dry ? $q->count() : $q->delete();
                $this->line("  캐시 {$table} : 만료 {$n}줄" . ($dry ? ' ( 지울 대상 )' : ' 지움'));
            }
        }

        // 2. 활동 로그
        $s = $archive->settings();
        $keep = '화면 열기 ' . ($s['view_days'] ? "{$s['view_days']}일" : '계속') . ' · 그 밖 ' . ($s['keep_days'] ? "{$s['keep_days']}일" : '계속')
              . ' · 백업 ' . ($s['archive'] ? '함' : '안 함');
        if ($dry) {
            $this->line("  활동 로그 ( {$keep} ) : 지울 대상 {$archive->countExpired()}줄");
            return self::SUCCESS;
        }
        $r = $archive->prune();
        $this->line("  활동 로그 ( {$keep} ) : {$r['deleted']}줄 지움" . ($r['archived'] ? " · 백업 {$r['archived']}줄 ( " . implode(' · ', $r['files']) . ' )' : ''));
        return self::SUCCESS;
    }
}
