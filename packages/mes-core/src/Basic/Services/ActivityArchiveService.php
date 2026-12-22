<?php

namespace MesCore\Basic\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use RuntimeException;

/**
 * 활동 로그 보관 · 백업 ( 12-22 ) — 표 activity_log 가 끝없이 늘지 않게
 *   보관 기간( 시스템 설정 log.* ) 이 지난 줄을 달별 압축 파일 storage/app/activity-archive/YYYY-MM.csv.gz 에 덧붙이고 DB 에서 지운다
 *     log.view_keep_days : 화면 열기( VIEW ) 보관 일수 · log.keep_days : 그 밖( 저장 · 로그인 … ) · 0 이하 = 지우지 않음
 *     log.archive        : 지우기 전에 백업 ( 끄면 그냥 지운다 )
 *   파일에 다 쓴 묶음만 지운다 — 쓰다 실패하면 예외 · 그 묶음은 DB 에 남는다
 *   덧붙이기 = gzip 조각을 이어 붙임 ( 표준 · 내려받을 때는 서버가 풀어서 CSV 로 준다 ) · 처음 만들 때만 BOM · 머리 줄
 *   지운 뒤 죽으면 다음 날 같은 줄이 한 번 더 들어갈 수 있다 → 첫 열 activity_log_idx 로 가린다
 *   부르는 곳 : mes:prune ( 매일 03:30 · CoreServiceProvider ) · 활동 로그 화면 [백업 파일]
 */
class ActivityArchiveService {

    public const DIR = 'app/activity-archive';
    private const CHUNK = 2000;
    private const NAME = '/^(\d{4}-\d{2})\.csv\.gz$/';

    // 파일 열 ( DB 열 이름 → 머리 줄 )
    private const COLS = [
        'activity_log_idx' => 'IDX', 'logged_at' => '일시', 'account_idx' => '계정 IDX', 'user_id' => '아이디', 'user_name' => '이름',
        'menu_code' => '메뉴 코드', 'menu_path' => '메뉴', 'action' => '활동 종류', 'action_name' => '활동', 'route_name' => '요청 이름',
        'method' => '방식', 'url' => '주소', 'target' => '대상', 'is_success' => '성공', 'status_code' => '응답 코드', 'message' => '실패 사유',
        'payload' => '보낸 값', 'ip' => 'IP', 'user_agent' => '브라우저',
    ];

    public function __construct(private PolicyService $policy) {}

    public static function dir(): string {
        return storage_path(self::DIR);
    }

    /** 보관 설정 — 기준일은 이날 0시 앞이 지울 대상 ( 지우지 않으면 null ) */
    public function settings(): array {
        $view  = (int) ($this->policy->get('log.view_keep_days') ?? 0);
        $other = (int) ($this->policy->get('log.keep_days') ?? 0);
        return [
            'view_days'  => $view > 0 ? $view : null,
            'keep_days'  => $other > 0 ? $other : null,
            'view_cut'   => $view > 0 ? Carbon::today()->subDays($view) : null,
            'other_cut'  => $other > 0 ? Carbon::today()->subDays($other) : null,
            'archive'    => $this->policy->get('log.archive') === true,
        ];
    }

    /** 보관 기간이 지난 줄 → ( 백업 ) → 삭제 · [ deleted, archived, files( 손댄 달 ) ] */
    public function prune(): array {
        $s = $this->settings();
        $out = ['deleted' => 0, 'archived' => 0, 'files' => []];
        if (!$s['view_cut'] && !$s['other_cut']) {
            return $out;
        }
        $last = 0;
        while (true) {
            $rows = $this->expired($s)->where('activity_log_idx', '>', $last)->orderBy('activity_log_idx')->limit(self::CHUNK)->get();
            if ($rows->isEmpty()) {
                break;
            }
            if ($s['archive']) {
                foreach ($rows->groupBy(fn ($r) => substr((string) $r->logged_at, 0, 7)) as $month => $group) {
                    $this->append($month, $group->all());
                    $out['files'][$month] = true;
                }
                $out['archived'] += $rows->count();
            }
            $ids = $rows->pluck('activity_log_idx')->all();
            DB::table('activity_log')->whereIn('activity_log_idx', $ids)->delete();
            $out['deleted'] += count($ids);
            $last = (int) end($ids);
        }
        $out['files'] = array_keys($out['files']);
        return $out;
    }

    /** 지울 대상 건수 ( 미리 보기 ) */
    public function countExpired(): int {
        $s = $this->settings();
        return $s['view_cut'] || $s['other_cut'] ? $this->expired($s)->count() : 0;
    }

    /** 백업 파일 목록 — 최근 달부터 */
    public function files(): array {
        $out = [];
        foreach (glob(self::dir() . '/*.csv.gz') ?: [] as $path) {
            if (!preg_match(self::NAME, basename($path), $m)) continue;
            $out[] = ['name' => basename($path), 'month' => $m[1], 'size' => filesize($path), 'updated_at' => date('Y-m-d H:i', filemtime($path))];
        }
        usort($out, fn ($a, $b) => strcmp($b['month'], $a['month']));
        return $out;
    }

    /** 파일 이름 → 경로 ( 이름 규칙에 맞고 있을 때만 · 아니면 null ) */
    public function path(string $name): ?string {
        if (!preg_match(self::NAME, $name)) return null;
        $path = self::dir() . '/' . $name;
        return is_file($path) ? $path : null;
    }

    private function expired(array $s) {
        return DB::table('activity_log')->where(function ($w) use ($s) {
            if ($s['view_cut'])  $w->orWhere(fn ($q) => $q->where('action', 'VIEW')->where('logged_at', '<', $s['view_cut']));
            if ($s['other_cut']) $w->orWhere(fn ($q) => $q->where('action', '<>', 'VIEW')->where('logged_at', '<', $s['other_cut']));
        });
    }

    // 한 달 파일에 덧붙인다 ( 다 쓰지 못하면 예외 )
    private function append(string $month, array $rows): void {
        if (!preg_match('/^\d{4}-\d{2}$/', $month)) {
            throw new RuntimeException("활동 로그 백업 : 일시가 올바르지 않은 줄 ( {$month} )");
        }
        File::ensureDirectoryExists(self::dir());
        $path = self::dir() . "/{$month}.csv.gz";
        $new  = !is_file($path);

        $buf = fopen('php://temp', 'w+');
        if ($new) {
            fwrite($buf, "\xEF\xBB\xBF");   // 엑셀이 UTF-8 로 읽게
            fputcsv($buf, array_values(self::COLS), ',', '"', '');
        }
        foreach ($rows as $r) {
            fputcsv($buf, array_map(fn ($c) => $r->{$c}, array_keys(self::COLS)), ',', '"', '');
        }
        rewind($buf);
        $csv = stream_get_contents($buf);
        fclose($buf);

        $gz = gzopen($path, 'ab6');
        if ($gz === false) {
            throw new RuntimeException("활동 로그 백업 파일을 열 수 없습니다 ( {$path} )");
        }
        $written = gzwrite($gz, $csv);
        $closed  = gzclose($gz);
        if ($written !== strlen($csv) || !$closed) {
            throw new RuntimeException("활동 로그 백업 파일에 다 쓰지 못했습니다 ( {$path} )");
        }
    }
}
