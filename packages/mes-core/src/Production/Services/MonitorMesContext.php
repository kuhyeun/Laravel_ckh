<?php

namespace MesCore\Production\Services;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use MesCore\Auth\Models\User;
use MesCore\Config\Controllers\EquipmentController;
use MesCore\Config\Models\Equipment;
use MesCore\Support\ItemLabel;
use MesCore\Support\OpSeq;

// 모니터링에서 MES가 관리하는 설비, 작업지시, 생산계획과 배치도를 읽는다.
// plc_code는 SKFI 설비 연결에만 사용한다. 화면 응답에는 포함하지 않는다.
class MonitorMesContext {

    public function read(string $screen): array {
        $today = now()->startOfDay();
        $equipment = Equipment::where('is_use', 'Y')->orderBy('equipment_name')->orderBy('equipment_idx')
            ->get(['equipment_idx', 'equipment_name', 'equipment_code', 'plc_code'])->keyBy('equipment_idx')->toArray();
        $data = [];
        if (in_array($screen, ['overview', 'rate'], true)) {
            $data['plans'] = $equipment ? $this->plans($equipment, $today->toDateString()) : [];
        }
        if (in_array($screen, ['overview', 'info', 'location'], true) && $equipment) {
            $equipment = $this->withJobs($equipment, $screen, $today);
        }
        if ($screen === 'location') {
            $data['width'] = EquipmentController::LAYOUT_W;
            $data['height'] = EquipmentController::LAYOUT_H;
            $data['boxes'] = DB::table('equipment_layout')
                ->where('kind', 'ZONE')->orWhereIn('equipment_idx', array_keys($equipment))
                ->orderBy('sort_order')->orderBy('equipment_layout_idx')->get()
                ->map(fn ($b) => [
                    'kind' => $b->kind, 'equipment_idx' => $b->equipment_idx, 'label' => $b->label,
                    'x' => (int) $b->x, 'y' => (int) $b->y, 'w' => (int) $b->w, 'h' => (int) $b->h,
                ])->all();
        }
        return ['equipments' => array_values($equipment)] + $data;
    }

    // 설비 묶음마다 한 줄. 묶음을 도입하기 전 공정만 대표 설비를 쓴다.
    private function assigned(array $equipment): Builder {
        $id = 'COALESCE(oe.equipment_idx, o.equipment_idx)';
        return DB::table('work_order_op as o')
            ->leftJoin('work_order_op_equipment as oe', 'oe.work_order_op_idx', '=', 'o.work_order_op_idx')
            ->join('work_order as w', 'w.work_order_idx', '=', 'o.work_order_idx')
            ->leftJoin('item as i', 'i.item_idx', '=', 'w.item_idx')
            ->where('w.status', '!=', 'CANCELED')->whereIn(DB::raw($id), array_keys($equipment))
            ->selectRaw("{$id} as equipment_idx")
            ->addSelect(['w.wo_no', 'w.target_qty', 'i.item_code', 'i.item_name', 'i.spec_unit']);
    }

    // 생산계획표와 같은 기간. 공정 기간이 비어 있으면 지시 착수일과 납기일을 쓴다.
    private function plans(array $equipment, string $day): array {
        return $this->assigned($equipment)
            ->whereNotNull('w.start_date')
            ->whereRaw('COALESCE(o.start_date, w.start_date) <= ?', [$day])
            ->where(fn ($q) => $q->whereRaw('COALESCE(o.due_date, w.due_date, o.start_date, w.start_date) >= ?', [$day])
                ->orWhereRaw('COALESCE(o.start_date, w.start_date) = ?', [$day]))
            ->selectRaw('COALESCE(o.due_date, w.due_date) as due')
            ->orderBy('due')->orderBy('w.wo_no')->orderBy('o.seq')->orderBy('oe.sort_order')->get()
            ->map(fn ($o) => [
                'equip' => $equipment[$o->equipment_idx]['equipment_name'], 'item' => $o->item_name,
                'code' => $o->item_code, 'qty' => (float) $o->target_qty, 'due' => $o->due,
            ])->all();
    }

    // 설비별 오늘 실적 합계와 가장 최근 실적 한 건만 가져온다.
    private function todayRuns(array $equipment, Carbon $today): Collection {
        $runs = DB::table('work_order_op_run')->where('is_canceled', 'N')->whereIn('equipment_idx', array_keys($equipment))
            ->where('worked_at', '>=', $today)->where('worked_at', '<', $today->copy()->addDay())
            ->select(['equipment_idx', 'work_order_op_idx', 'operator_idx', 'worked_at'])
            ->selectRaw('SUM(qty) OVER (PARTITION BY equipment_idx) as today_qty')
            ->selectRaw('COUNT(*) OVER (PARTITION BY equipment_idx) as today_runs')
            ->selectRaw('ROW_NUMBER() OVER (PARTITION BY equipment_idx ORDER BY worked_at DESC, run_idx DESC) as rn');

        return DB::query()->fromSub($runs, 'r')->where('r.rn', 1)
            ->join('work_order_op as o', 'o.work_order_op_idx', '=', 'r.work_order_op_idx')
            ->join('work_order as w', 'w.work_order_idx', '=', 'o.work_order_idx')
            ->leftJoin('item as i', 'i.item_idx', '=', 'w.item_idx')
            ->leftJoin('process as p', 'p.process_idx', '=', 'o.process_idx')
            ->get(['r.*', 'w.wo_no', 'i.item_name', 'i.item_code', 'i.spec_unit', 'o.seq', 'p.system_key', 'p.process_name'])
            ->keyBy('equipment_idx');
    }

    private function withJobs(array $equipment, string $screen, Carbon $today): array {
        $ops = $this->assigned($equipment)
            ->leftJoin('process as p', 'p.process_idx', '=', 'o.process_idx')
            ->whereIn('o.status', $screen === 'info' ? ['RUN', 'WAIT'] : ['RUN'])
            ->whereIn('w.status', ['RUN', 'WAIT'])
            ->addSelect(['o.status', 'o.seq', 'o.qty', 'o.worker_idx', 'oe.op_equipment_idx', 'p.system_key', 'p.process_name'])
            ->orderByDesc('o.started_at')->orderByRaw('COALESCE(o.start_date, w.start_date)')
            ->orderBy('w.wo_no')->orderBy('o.seq')->get();
        $open = $ops->where('status', 'RUN')->unique('equipment_idx')->keyBy('equipment_idx');
        $waiting = $ops->where('status', 'WAIT')->groupBy('equipment_idx');
        $runs = $this->todayRuns($equipment, $today);
        $workers = $screen === 'info'
            ? DB::table('work_order_op_worker')->whereIn('op_equipment_idx', $open->pluck('op_equipment_idx')->filter())
                ->orderBy('sort_order')->get(['op_equipment_idx', 'worker_idx'])
            : collect();
        $names = $screen === 'overview' ? collect() : User::namesFor($runs->pluck('operator_idx')
            ->concat($workers->pluck('worker_idx'))->concat($open->pluck('worker_idx')));
        $byCrew = $workers->groupBy('op_equipment_idx');

        foreach (array_keys($equipment) as $id) {
            $op = $open[$id] ?? null;
            $last = $runs[$id] ?? null;
            $cur = $op ?? $last;
            if ($screen !== 'location') {
                $equipment[$id]['source'] = $op ? 'ASSIGNED' : ($last ? 'RECENT' : 'NONE');
            }
            if ($screen === 'overview') {
                $equipment[$id]['job'] = $cur ? ['item' => ItemLabel::of($cur)] : null;
                continue;
            }
            $operator = $names[$last?->operator_idx] ?? null;
            $process = $cur ? OpSeq::name($cur->seq, OpSeq::isRmKey($cur->system_key), $cur->process_name) : null;

            if ($screen === 'location') {
                $equipment[$id]['stats'] = [
                    'today_qty' => (float) ($last->today_qty ?? 0), 'today_runs' => (int) ($last->today_runs ?? 0),
                    'last_at' => $last ? substr($last->worked_at, 11, 5) : null,
                    'operator' => $operator, 'running' => (bool) $op,
                    'current' => $cur ? [
                        'wo_no' => $cur->wo_no, 'item' => ItemLabel::of($cur), 'unit' => $cur->spec_unit,
                        'op' => $op ? $process : null, 'qty' => $op ? (float) $op->qty : null,
                        'target' => $op ? (float) $op->target_qty : null,
                    ] : null,
                ];
                continue;
            }

            $equipment[$id]['job'] = null;
            if ($cur) {
                $workerIds = $op?->op_equipment_idx
                    ? ($byCrew[$op->op_equipment_idx] ?? collect())->pluck('worker_idx')
                    : collect([$op?->worker_idx]);
                $equipment[$id]['job'] = [
                    'item' => $cur->item_name, 'code' => $cur->item_code,
                    'wo_no' => $cur->wo_no, 'process' => $process,
                    'worker' => $op ? ($workerIds->map(fn ($idx) => $names[$idx] ?? null)->filter()->implode(', ') ?: null) : $operator,
                    'target' => $op ? (float) $op->target_qty : null, 'done' => $op ? (float) $op->qty : null,
                ];
            }
            $equipment[$id]['next'] = ($waiting[$id] ?? collect())->map(fn ($o) => [
                'wo_no' => $o->wo_no, 'item' => ItemLabel::of($o), 'qty' => (float) $o->target_qty,
            ])->all();
        }
        return $equipment;
    }
}
