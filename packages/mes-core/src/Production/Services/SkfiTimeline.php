<?php

namespace MesCore\Production\Services;

/** SKFI의 분별 spectrum을 상태 띠와 가동률에 공통 적용한다. */
class SkfiTimeline
{
    public static function status(array $machine): array
    {
        if (!$machine) {
            return ['UNKNOWN', 'SKFI 미연결'];
        }
        if ($machine['collection_paused'] ?? false) {
            return ['UNKNOWN', '수집 중지'];
        }
        $status = $machine['status'] ?? 'Unknown';
        if (!($machine['is_online'] ?? false) || $status === 'Disconnected') {
            return ['UNKNOWN', '연결 끊김'];
        }
        $warning = trim((string) ($machine['warning_message'] ?? '')) ?: null;

        return match ($status) {
            'Run' => ['RUN', $warning],
            'Hold' => ['IDLE', $warning ?? '일시 대기'],
            'Stop' => ['STOP', $warning ?? (($machine['program_completed'] ?? false) ? '가공 완료' : '정지')],
            'Alarm' => ['STOP', $warning ?? '알람'],
            'Emergency' => ['STOP', '비상정지'],
            default => ['UNKNOWN', $warning ?? '상태 미확인'],
        };
    }

    public static function read(string $spectrum, int $nowMinute, string $current, string $screen): array
    {
        // AvailabilityReport와 동일하게 완료된 분의 1~6만 분모에 포함한다. 0은 미수집.
        $limit = min($nowMinute, strlen($spectrum));
        $hm = static fn (int $m) => sprintf('%02d:%02d', intdiv($m, 60), $m % 60);
        if ($screen === 'info') {
            $first = strpos($spectrum, '3');
            return ['started_at' => $first !== false && $first < $limit ? $hm($first) : null];
        }

        $run = $known = array_fill(0, 24, 0);
        $segs = [];
        $previous = null;
        for ($minute = 0; $minute < $limit; ++$minute) {
            $state = match ($spectrum[$minute]) {
                '3' => 'RUN',
                '2', '4' => 'IDLE',
                '1', '5', '6' => 'STOP',
                default => null,
            };
            if ($state !== null) {
                $hour = intdiv($minute, 60);
                ++$known[$hour];
                if ($state === 'RUN') {
                    ++$run[$hour];
                }
                if ($screen === 'rate') {
                    continue;
                }
                if ($state !== $previous) {
                    $segs[] = ['state' => $state, 'from' => $minute, 'to' => $minute + 1];
                } else {
                    $segs[array_key_last($segs)]['to'] = $minute + 1;
                }
            }
            $previous = $state;
        }

        $percent = static fn (int $r, int $k) => $k ? (int) round(100 * $r / $k) : null;
        $rate = $percent(array_sum($run), array_sum($known));
        if ($screen === 'rate') {
            return ['rate' => $rate, 'hourly' => array_map($percent, $run, $known)];
        }

        // 실시간 상태가 마지막 구간과 이어지는 경우에만 지속 시간을 표시한다.
        $last = end($segs);
        $from = $last && $last['to'] === $nowMinute && $last['state'] === $current ? $last['from'] : null;
        $result = [
            'rate' => $rate,
            'minutes' => $from === null ? null : $nowMinute - $from,
            'since' => $from === null ? null : $hm($from),
        ];
        if ($screen === 'status') {
            $result['segs'] = $segs;
        }

        return $result;
    }
}
