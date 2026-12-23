<?php

namespace MesCore\Production\Services;

use Illuminate\Support\Arr;

// SKFI와 주고받는 설비 식별자는 서버에서만 사용한다. 클라이언트는 MES 설비 번호로 편집한다.
final class SkfiFloor
{
    private const TELEMETRY = [
        'status', 'is_online', 'collection_paused', 'has_alarm', 'alarm_code', 'alarm_message',
        'controller_type', 'timestamp', 'main_program', 'run_program', 'signal_availability',
        'progress', 'progress_hint', 'progress_last_confirmed', 'program_completed',
        'spindle_load', 'feed_override', 'spindle_override',
    ];

    private array $toSkfi = [];

    private array $toMes = [];

    private array $machines = [];

    private array $protectedPins = [];

    private ?array $data;

    public function __construct(private array $floor, array $live, array $equipment)
    {
        $scope = $floor['allowed_machine_ids'];
        $matches = SkfiEquipmentMatcher::match($equipment, $live, $scope);
        $byId = [];
        foreach ($live as $machine) {
            $byId[SkfiEquipmentMatcher::key($machine['machine_id'] ?? '')] = $machine;
        }
        foreach ($scope as $machineId) {
            $key = SkfiEquipmentMatcher::key($machineId);
            if (! isset($matches[$key])) {
                continue;
            }
            $row = $equipment[$matches[$key]];
            $id = 'mes-'.$row['equipment_idx'];
            $this->toSkfi[$id] = (string) $machineId;
            $this->toMes[$key] = $id;
            $this->machines[] = ['machine_id' => $id, 'name' => $row['equipment_name']] + Arr::only($byId[$key], self::TELEMETRY);
        }

        $this->data = $floor['data'];
        if ($this->data !== null) {
            $visible = [];
            foreach ($this->data['pins'] as $pin) {
                $id = $this->toMes[SkfiEquipmentMatcher::key($pin['id'] ?? '')] ?? null;
                if ($id === null) {
                    $this->protectedPins[] = $pin;
                } else {
                    $visible[] = ['id' => $id] + $pin;
                }
            }
            $this->data['pins'] = $visible;
        }
    }

    public function modelIds(): array
    {
        return array_column($this->data['pins'] ?? [], 'modelAsset');
    }

    // SKFI revision이 같아도 관리자가 MES의 PLC 연결을 고쳤을 수 있다.
    public function token(string $revision): string
    {
        return hash_hmac('sha256', serialize([$this->floor['floor_id'], $revision, $this->toSkfi]), (string) config('app.key'));
    }

    // 기본 배치도의 자동 배치는 유지한다. 추가 도면의 모니터링·실시간 연결은 저장된 설비만 대상으로 한다.
    private function monitoredMachines(): array
    {
        return $this->floor['floor_id'] === 'default'
            ? $this->toSkfi
            : array_intersect_key($this->toSkfi, array_column($this->data['pins'] ?? [], null, 'id'));
    }

    private function deletable(): bool
    {
        return $this->floor['floor_id'] !== 'default' && ! $this->protectedPins
            && ($this->floor['can_delete_floor'] ?? true) === true;
    }

    public function read(array $snapshot, bool $editor, ?string $previous, bool $canDelete = false): array
    {
        $revision = $this->floor['revision'];
        $token = $this->token($revision);
        $manage = $editor && ($this->floor['can_manage_floors'] ?? false) === true;
        $scope = $editor ? $this->toSkfi : $this->monitoredMachines();
        $spectrum = [];
        foreach ($snapshot['spectrum'] as $key => $value) {
            $id = $this->toMes[SkfiEquipmentMatcher::key($key)] ?? null;
            if (isset($scope[$id]) && is_string($value)) {
                $spectrum[$id] = $value;
            }
        }

        return [
            'floor_id' => $this->floor['floor_id'], 'floors' => $this->floor['floors'],
            'catalog_revision' => $this->floor['catalog_revision'], 'can_manage_floors' => $manage,
            'can_delete_floor' => $manage && $canDelete && $this->deletable(),
            'revision' => $revision, 'layout_token' => $token, 'unchanged' => $previous === $token,
            'server_time' => $this->floor['server_time'] ?? null,
            'can_write' => $editor && ($this->floor['can_write'] ?? false) === true,
            'allowed_machine_ids' => array_keys($scope),
            'machines' => array_values(array_filter($this->machines, fn ($machine) => isset($scope[$machine['machine_id']]))),
            'spectrum' => (object) $spectrum, 'spectrum_time' => $snapshot['now']->toIso8601String(),
        ] + ($previous === $token ? [] : ['data' => $this->data]);
    }

    private function checkRevision(string $revision, string $token): void
    {
        if ($revision !== $this->floor['revision'] || ! hash_equals($this->token($revision), $token)) {
            throw new SkfiFloorException(409, '배치도 또는 PLC 연결이 변경되었습니다. 최신 배치를 다시 불러오세요.');
        }
    }

    // 브라우저에서 설비 ID를 받지 않는다. 티켓 발급 시점에 다시 확인한 PLC 연결만 SKFI로 보낸다.
    public function streamMachines(string $token): array
    {
        $this->checkRevision($this->floor['revision'], $token);
        $scope = $this->monitoredMachines();
        if (! $scope) {
            throw new SkfiFloorException(403, '실시간 현황을 조회할 수 있는 설비가 없습니다.');
        }
        if (count($scope) > 512) {
            throw new SkfiFloorException(413, '실시간 연결은 설비 512대까지 지원합니다.');
        }

        $machines = [];
        foreach ($scope as $alias => $id) {
            $machines[] = compact('id', 'alias');
        }

        return $machines;
    }

    public function checkDeletion(string $revision, string $token): void
    {
        $this->checkRevision($revision, $token);
        if (! $this->deletable()) {
            throw new SkfiFloorException(409, '기본 배치도나 보호된 설비가 있는 배치도는 삭제할 수 없습니다.', 'floor_scope_conflict');
        }
    }

    public function forSave(string $revision, string $token, ?array $data): ?array
    {
        $this->checkRevision($revision, $token);

        if ($data === null) {
            if ($this->protectedPins) {
                throw new SkfiFloorException(422, 'MES와 연결되지 않은 SKFI 설비가 있어 전체 초기화할 수 없습니다.');
            }

            return null;
        }
        if (! in_array($data['version'] ?? null, [2, 3], true) || ! is_array($data['pins'] ?? null) || ! array_is_list($data['pins'])) {
            throw new SkfiFloorException(422, 'SKFI 배치도 형식을 확인하세요.');
        }

        $sent = [];
        foreach ($data['pins'] as $index => $pin) {
            $id = $pin['id'] ?? null;
            if (! is_string($id) || ! isset($this->toSkfi[$id]) || isset($sent[$id])) {
                throw new SkfiFloorException(422, 'PLC 코드가 일치하는 설비만 한 번씩 배치할 수 있습니다.');
            }
            $sent[$id] = true;
            $data['pins'][$index]['id'] = $this->toSkfi[$id];
        }

        // MES에서 볼 수 없는 기존 SKFI 설비는 편집하거나 지우지 않는다.
        foreach ($this->protectedPins as $pin) {
            if ($this->data['version'] === 1) {
                $pin = $this->fromGrid($pin);
            }
            if ($data['version'] === 2 && (isset($pin['model']) || isset($pin['modelAsset']))) {
                $data['version'] = 3;
                $data['walls'] = $data['fixtures'] = [];
            }
            $data['pins'][] = $pin;
        }

        return $data;
    }

    // SKFI freeFloorPlan의 기존 격자 → 자유 배치 변환과 같은 셀 중심 좌표.
    private function fromGrid(array $pin): array
    {
        $columns = $this->data['columns'];
        $slot = $pin['slot'];

        return [
            'id' => $pin['id'], 'zone' => $pin['zone'], 'size' => 100, 'rotation' => 0,
            'x' => (int) round(($slot % $columns + 0.5) * 10000 / $columns),
            'y' => (int) round((intdiv($slot, $columns) + 0.5) * 10000 / $this->data['rows']),
        ];
    }
}
