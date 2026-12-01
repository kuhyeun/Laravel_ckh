<?php

namespace MesCore\Support;

use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Validation\ValidationException;

/**
 * 점검 기준 · 점검 기준날짜 ( 12-01 — 설비 · 계측기 · 설비 보전이 같이 쓴다 · 처음은 11-19 설비관리 )
 *   cycle : NONE 미지정 · WEEKLY 주간 · MONTHLY 월간 · YEARLY 연간
 *   base  : 주간 = 요일 1 ~ 7( 월 ~ 일 ) · 월간 = 날 1 ~ 31 · 연간 = 날짜 YYYY-MM-DD ( 월 · 일만 쓴다 )
 *   월간에서 그 달에 없는 날( 29 ~ 31일 )은 그 달의 말일 · 연간 2월 29일은 윤년이 아니면 2월 28일 ( 화면 CheckCycleField 와 같은 규칙 )
 *   미점검 ( overdue ) : 오늘보다 앞선 마지막 점검 예정일 이후 점검 기록이 없으면 — 등록하기 전 예정일은 보지 않는다
 */
class CheckSchedule {

    public const CYCLES   = ['NONE' => '미지정', 'WEEKLY' => '주간', 'MONTHLY' => '월간', 'YEARLY' => '연간'];
    public const WEEKDAYS = ['1' => '월', '2' => '화', '3' => '수', '4' => '목', '5' => '금', '6' => '토', '7' => '일'];

    /** $from( 기본 오늘 ) 이후 처음 오는 점검일 ( 오늘이 점검일이면 오늘 ) · 미지정이면 null */
    public static function next(?string $cycle, ?string $base, ?CarbonInterface $from = null): ?Carbon {
        $from = Carbon::parse(($from ?? now())->toDateString());
        $base = (string) $base;
        if ($base === '') return null;
        switch ($cycle) {
            case 'WEEKLY':
                $dow = (int) $base;
                return $dow >= 1 && $dow <= 7 ? $from->copy()->addDays(($dow - $from->dayOfWeekIso + 7) % 7) : null;
            case 'MONTHLY':
                $day = (int) $base;
                if ($day < 1 || $day > 31) return null;
                $at = fn (Carbon $m) => $m->copy()->day(min($day, $m->daysInMonth));
                $d  = $at($from->copy()->startOfMonth());
                return $d->lt($from) ? $at($from->copy()->startOfMonth()->addMonthNoOverflow()) : $d;
            case 'YEARLY':
                if (!preg_match('/^\d{4}-(\d{2})-(\d{2})$/', $base, $m)) return null;
                $at = fn (int $y) => Carbon::create($y, (int) $m[1], 1)->day(min((int) $m[2], Carbon::create($y, (int) $m[1], 1)->daysInMonth));
                $d  = $at($from->year);
                return $d->lt($from) ? $at($from->year + 1) : $d;
        }
        return null;
    }

    /** $before( 기본 오늘 ) 보다 앞선 마지막 점검 예정일 · 미지정이면 null */
    public static function previous(?string $cycle, ?string $base, ?CarbonInterface $before = null): ?Carbon {
        $before = Carbon::parse(($before ?? now())->toDateString());
        $back = match ($cycle) {
            'WEEKLY'  => $before->copy()->subDays(7),
            'MONTHLY' => $before->copy()->startOfMonth()->subMonthNoOverflow(),
            'YEARLY'  => $before->copy()->subYear()->startOfYear(),
            default   => null,
        };
        if (!$back) return null;
        $prev = null;
        for ($d = self::next($cycle, $base, $back); $d && $d->lt($before); $d = self::next($cycle, $base, $d->copy()->addDay())) {
            $prev = $d;
        }
        return $prev;
    }

    /**
     * 미점검 예정일 — 오늘보다 앞선 마지막 예정일에 ( 그날 이후 ) 점검 기록이 없으면 그 날짜 · 아니면 null
     *   $since : 등록일 ( 그보다 앞선 예정일은 보지 않는다 ) · $lastCheck : 마지막 점검일
     */
    public static function missed(?string $cycle, ?string $base, ?string $lastCheck, ?string $since = null): ?string {
        $prev = self::previous($cycle, $base);
        if (!$prev) return null;
        $p = $prev->toDateString();
        if ($since && $p < substr($since, 0, 10)) return null;
        return ($lastCheck && $lastCheck >= $p) ? null : $p;
    }

    // 점검 기준 글자 — 예: 주간 · 월요일 / 월간 · 15일 / 연간 · 03-02
    public static function text(?string $cycle, ?string $base): string {
        $c = self::CYCLES[$cycle] ?? '미지정';
        return match ($cycle) {
            'WEEKLY'  => $base ? "{$c} · " . (self::WEEKDAYS[$base] ?? $base) . '요일' : $c,
            'MONTHLY' => $base ? "{$c} · {$base}일" : $c,
            'YEARLY'  => $base ? "{$c} · " . substr($base, 5) : $c,
            default   => '',
        };
    }

    /** 저장 값 맞추기 — 점검 기준에 맞는 기준날짜만 ( 미지정이면 null ) · 틀리면 422 ( $field ) */
    public static function normalizeBase(string $cycle, ?string $base, string $field = 'check_base'): ?string {
        $base = trim((string) $base);
        $bad  = match ($cycle) {
            'WEEKLY'  => !array_key_exists($base, self::WEEKDAYS),
            'MONTHLY' => !ctype_digit($base) || (int) $base < 1 || (int) $base > 31,
            'YEARLY'  => !preg_match('/^\d{4}-\d{2}-\d{2}$/', $base) || !checkdate((int) substr($base, 5, 2), (int) substr($base, 8, 2), (int) substr($base, 0, 4)),
            default   => false,
        };
        if ($bad) {
            throw ValidationException::withMessages([$field => [match ($cycle) {
                'WEEKLY' => '점검 요일을 고르세요.', 'MONTHLY' => '점검 날( 1 ~ 31일 )을 고르세요.', default => '점검 기준날짜를 고르세요.',
            }]]);
        }
        return $cycle === 'NONE' ? null : (string) ($cycle === 'MONTHLY' ? (int) $base : $base);
    }
}
