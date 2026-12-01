<?php

namespace MesCore\Quality\Services;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use MesCore\Production\Models\WorkOrderOp;

/**
 * 불량이 난 설비 ( 12-01 · 설비별 불량분석 ) — 공정 불량( insp_type PROCESS )에만
 *   ① 실적에 붙은 불량( run_idx )      → 그 실적의 설비                    RUN    ( 정확 )
 *   ② 검사에서 고른 설비               → 그대로                            MANUAL ( 정확 )
 *   ③ 그 공정 실적 중 검사 시각에 시작돼 있던 마지막 실적( 없으면 마지막 실적 ) → 그 설비   AUTO ( 추정 )
 *   ④ 그 공정에 배정된 설비가 하나     → 그 설비                            AUTO ( 추정 )
 *   못 정하면 null ( 설비 미지정 )
 *   기준 공정 : 검사 공정( 공정 구분 검사 )의 불량은 바로 앞 생산 공정 — 검사 공정 설비는 불량을 만든 설비가 아니다
 */
class DefectEquipment {

    public const SOURCES = ['RUN' => '실적', 'MANUAL' => '선택', 'AUTO' => '추정'];

    /** @return array{0: ?int, 1: ?string} [ 설비 IDX, 근거 ] */
    public function resolve(?int $opIdx, ?int $runIdx, $at = null): array {
        if ($runIdx) {
            $eq = DB::table('work_order_op_run')->where('run_idx', $runIdx)->value('equipment_idx');
            if ($eq) return [(int) $eq, 'RUN'];
        }
        $target = $this->targetOp($opIdx);
        if (!$target) return [null, null];
        $at = $at ? Carbon::parse($at) : now();

        $runs = DB::table('work_order_op_run')->where('work_order_op_idx', $target->work_order_op_idx)->where('is_canceled', 'N')->whereNotNull('equipment_idx');
        $eq = (clone $runs)->where('started_at', '<=', $at)->orderByDesc('started_at')->orderByDesc('run_idx')->value('equipment_idx')
            ?? (clone $runs)->orderByDesc('worked_at')->orderByDesc('run_idx')->value('equipment_idx');
        if ($eq) return [(int) $eq, 'AUTO'];

        $assigned = $this->assigned($target);
        return count($assigned) === 1 ? [$assigned[0], 'AUTO'] : [null, null];
    }

    /**
     * 검사 화면의 설비 고르기 — 이 작업지시의 생산 공정들에 배정 · 실적이 있는 설비 ( 기준 공정 먼저 ) + 기본값
     * @return array{options: array, default: ?int}
     */
    public function candidates(int $opIdx): array {
        $op = WorkOrderOp::with('process')->find($opIdx);
        if (!$op) return ['options' => [], 'default' => null];
        $target = $this->targetOp($opIdx);
        $ops = WorkOrderOp::with('process')->where('work_order_idx', $op->work_order_idx)->orderBy('seq')->get()
            ->reject(fn (WorkOrderOp $o) => $o->isInspectionOp());
        $byEq = [];
        foreach ($ops as $o) {
            $ids = array_unique(array_merge($this->assigned($o),
                DB::table('work_order_op_run')->where('work_order_op_idx', $o->work_order_op_idx)->where('is_canceled', 'N')->whereNotNull('equipment_idx')->pluck('equipment_idx')->map(fn ($x) => (int) $x)->all()));
            foreach ($ids as $id) {
                $byEq[$id] ??= ['equipment_idx' => $id, 'ops' => [], 'first' => $target && $o->work_order_op_idx === $target->work_order_op_idx];
                $byEq[$id]['ops'][] = $o->process?->process_name;
                if ($target && $o->work_order_op_idx === $target->work_order_op_idx) $byEq[$id]['first'] = true;
            }
        }
        $names = DB::table('equipment')->whereIn('equipment_idx', array_keys($byEq) ?: [0])->pluck('equipment_name', 'equipment_idx');
        $options = collect($byEq)->sortByDesc('first')->map(fn ($e) => [
            'value' => $e['equipment_idx'],
            'label' => ($names[$e['equipment_idx']] ?? "#{$e['equipment_idx']}") . ' ( ' . implode(' · ', array_unique(array_filter($e['ops']))) . ' )',
        ])->values()->all();
        [$default] = $this->resolve($opIdx, null, now());
        return ['options' => $options, 'default' => $default];
    }

    // 기준 공정 : 검사 공정이면 바로 앞 생산 공정 ( 없으면 null ) · 아니면 그 공정
    private function targetOp(?int $opIdx): ?WorkOrderOp {
        if (!$opIdx) return null;
        $op = WorkOrderOp::with('process')->find($opIdx);
        if (!$op || !$op->isInspectionOp()) return $op;
        return WorkOrderOp::with('process')->where('work_order_idx', $op->work_order_idx)->where('seq', '<', $op->seq)->orderByDesc('seq')->get()
            ->first(fn (WorkOrderOp $o) => !$o->isInspectionOp());
    }

    // 공정에 배정된 설비 ( 대표 + 여러 대 )
    private function assigned(WorkOrderOp $op): array {
        $ids = DB::table('work_order_op_equipment')->where('work_order_op_idx', $op->work_order_op_idx)->pluck('equipment_idx')->map(fn ($x) => (int) $x)->all();
        if ($op->equipment_idx) $ids[] = (int) $op->equipment_idx;
        return array_values(array_unique($ids));
    }
}
