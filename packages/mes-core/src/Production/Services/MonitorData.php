<?php

namespace MesCore\Production\Services;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;

class MonitorData
{
    public function __construct(private SkfiClient $skfi, private MonitorMesContext $mes) {}

    public function read(string $screen): array
    {
        $snapshot = $this->skfi->snapshot($screen);
        $context = $this->mesContext($screen);
        $now = $snapshot['now'];
        $minute = $now->hour * 60 + $now->minute;
        $warnings = $snapshot['warnings'];

        $machines = $this->byMachine($snapshot['machines']);
        $analytics = $this->byMachine($snapshot['analytics']);
        $spectrum = [];
        foreach ($snapshot['spectrum'] as $id => $history) {
            if (is_string($history)) {
                $spectrum[$this->key($id)] = $history;
            }
        }

        $equipment = $context['equipments'];
        unset($context['equipments']);
        // 위치 화면은 배치도와 같은 기준으로 연결한다. 설비코드·이름 대체 연결은 다른 화면에서만 허용한다.
        $floor = $screen === 'location';
        $matches = $floor
            ? SkfiEquipmentMatcher::match($equipment, $snapshot['machines'])
            : $this->matchEquipment($equipment, $machines);
        if ($floor) {
            $machines = array_intersect_key($machines, $matches);
            if (!$machines && !$warnings) {
                $warnings[] = 'SKFI 설비와 PLC 코드가 일치하는 사용 중인 MES 설비가 없습니다.';
            }
        }
        $rows = $names = [];
        foreach ($machines as $id => $machine) {
            $mes = [];
            if (isset($matches[$id])) {
                $mes = $equipment[$matches[$id]];
                unset($equipment[$matches[$id]]);
            }
            $row = $this->row($screen, $minute, $mes, $machine, $analytics[$id] ?? [], $spectrum[$id] ?? '');
            $names[$id] = $row['name'];
            $rows[] = $row;
        }
        // 다른 화면에서는 MES에만 있는 설비의 작업지시도 유지한다.
        if ($floor) {
            $equipment = [];
        } elseif ($equipment && !$warnings) {
            $warnings[] = 'SKFI에 연결되지 않은 MES 설비 '.count($equipment).'대 · 설비관리에서 PLC 코드를 확인하세요.';
        }
        foreach ($equipment as $mes) {
            $rows[] = $this->row($screen, $minute, $mes, [], [], '');
        }

        if ($screen === 'result') {
            $context['feed'] = $this->feed($snapshot['cycles'], $names, $now);
            $context['hourly'] = $snapshot['hourly'];
        }

        return $context + [
            'equipments' => $rows,
            'now' => $now->format('H:i:s'),
            'nowMinute' => $minute,
            'warnings' => array_values(array_unique($warnings)),
        ];
    }

    // MES 쪽( 설비 · 작업지시 · 계획 · 오늘 실적 )도 SKFI 와 같은 10초 경계로 TV 끼리 나눠 쓴다 ( 12-30 · 코드 점검 )
    //   TV 가 여러 대여도 10초에 한 번만 조회 — 날짜가 바뀌면 키가 달라진다
    private function mesContext(string $screen): array
    {
        $clock = CarbonImmutable::now();
        $expires = $clock->addSeconds(10 - $clock->second % 10)->startOfSecond();
        return Cache::remember('monitor:mes:'.$screen.':'.$clock->toDateString(), $expires, fn () => $this->mes->read($screen));
    }

    private function key(string $id): string
    {
        return mb_strtolower(trim($id));
    }

    private function byMachine(array $data): array
    {
        $rows = [];
        foreach ($data as $row) {
            $id = $this->key($row['machine_id'] ?? '');
            if ($id !== '') {
                $rows[$id] = $row;
            }
        }

        return $rows;
    }

    // 명시된 PLC 코드가 우선이다. 코드가 없을 때만 설비코드, 설비명 순으로 찾는다.
    // 같은 우선순위의 중복 연결은 임의로 선택하지 않는다.
    private function matchEquipment(array $equipment, array $machines): array
    {
        $matches = $claimed = [];
        foreach (['plc_code', 'equipment_code', 'equipment_name'] as $field) {
            $candidates = [];
            foreach ($equipment as $index => $row) {
                if (isset($claimed[$index]) || ($field !== 'plc_code' && trim((string) $row['plc_code']) !== '')) {
                    continue;
                }
                $id = $this->key($row[$field] ?? '');
                if (isset($machines[$id]) && !array_key_exists($id, $matches)) {
                    $candidates[$id][] = $index;
                    $claimed[$index] = true;
                }
            }
            foreach ($candidates as $id => $indices) {
                $matches[$id] = count($indices) === 1 ? $indices[0] : null;
            }
        }

        return $matches;
    }

    private function row(string $screen, int $minute, array $mes, array $machine, array $metrics, string $history): array
    {
        [$state, $reason] = SkfiTimeline::status($machine);
        $row = [
            'id' => $mes ? 'mes-'.$mes['equipment_idx'] : 'skfi-'.hash('sha256', $machine['machine_id']),
            'name' => $mes['equipment_name'] ?? $machine['name'] ?? $machine['machine_id'],
            'state' => $state,
            'reason' => $reason,
        ];
        if (in_array($screen, ['info', 'overview', 'result', 'location'], true)) {
            $row['production'] = $metrics['production'] ?? null;
            $row['program'] = ($machine['main_program'] ?? null) ?: ($machine['run_program'] ?? null);
            if ($screen !== 'location') {
                $quality = $metrics['quality_available'] ?? false;
                $row['good'] = $quality ? ($metrics['good_production'] ?? null) : null;
                $row['bad'] = $quality ? ($metrics['bad_production'] ?? null) : null;
                $row['pending'] = $metrics['pending_production'] ?? null;
            }
        }
        if (in_array($screen, ['rate', 'status', 'location', 'info'], true)) {
            $row += SkfiTimeline::read($history, $minute, $state, $screen);
        }
        if (in_array($screen, ['overview', 'info'], true)) {
            $row['source'] = $mes['source'] ?? 'NONE';
            $row['job'] = $mes['job'] ?? null;
            $row['next'] = $mes['next'] ?? [];
        }
        if ($screen === 'location') {
            $row['equipment_idx'] = $mes['equipment_idx'] ?? null;
            $row += $mes['stats'] ?? [];
        }

        return $row;
    }

    private function feed(array $cycles, array $names, CarbonImmutable $now): array
    {
        $feed = [];
        foreach ($cycles as $cycle) {
            $id = $this->key($cycle['machine_id'] ?? '');
            if (!isset($names[$id]) || !is_string($cycle['timestamp'] ?? null) || strtotime($cycle['timestamp']) === false) {
                continue;
            }
            $at = CarbonImmutable::parse($cycle['timestamp'])->setTimezone($now->timezone);
            if (!$at->isSameDay($now)) {
                continue;
            }
            $feed[] = [
                'id' => hash('sha256', $cycle['cycle_key'] ?? $id.$cycle['timestamp']),
                'at' => $at->format('H:i:s'),
                'equip' => $names[$id],
                'item' => $cycle['main_program'] ?? null,
                'quality' => $cycle['quality_status'] ?? 'Unknown',
                'seconds' => $cycle['cycle_time'] ?? null,
            ];
        }

        return $feed;
    }
}
