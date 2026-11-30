<?php

namespace MesCore\Production\Controllers;

use MesCore\Http\Controller;
use MesCore\Auth\Models\User;
use MesCore\Config\Models\Equipment;
use MesCore\Production\Models\WorkOrderOp;
use Illuminate\Support\Facades\DB;

// 모니터링 > 위치별 상태정보 ( 12006 · 11-30 ) — 설비 배치도( 설비관리 [설비 위치 지정] · equipment_layout ) 위에 설비 상태
//   배치 · 오늘 생산( 설비별 실적 합 · 건수 · 마지막 시각 ) · 지금 작업( 진행 중 공정 → 없으면 오늘 마지막 실적 ) = 실제 데이터
//   가동 · 대기 · 정지 상태는 아직 받아 올 길이 없어 화면이 예시 값을 쓴다 ( 설비별 상태현황과 같은 monitorScreensMock — 설비 상태 입력 · PLC 연동 뒤 바꾼다 )
class MonitorLocationController extends Controller {

    public function show() {
        $equipments = Equipment::where('is_use', 'Y')->orderBy('equipment_name')->get(['equipment_idx', 'equipment_code', 'equipment_name']);
        $useIds     = $equipments->pluck('equipment_idx')->flip();
        $boxes = DB::table('equipment_layout')->orderBy('sort_order')->orderBy('equipment_layout_idx')->get()
            ->filter(fn ($b) => $b->kind === 'ZONE' || isset($useIds[$b->equipment_idx]))
            ->map(fn ($b) => ['kind' => $b->kind, 'equipment_idx' => $b->equipment_idx, 'label' => $b->label, 'x' => (int) $b->x, 'y' => (int) $b->y, 'w' => (int) $b->w, 'h' => (int) $b->h])
            ->values();

        // 오늘 실적 ( 설비별 )
        $from = now()->startOfDay();
        $to   = $from->copy()->addDay();
        $runs = DB::table('work_order_op_run as r')
            ->join('work_order_op as o', 'o.work_order_op_idx', '=', 'r.work_order_op_idx')
            ->join('work_order as w', 'w.work_order_idx', '=', 'o.work_order_idx')
            ->leftJoin('item as i', 'i.item_idx', '=', 'w.item_idx')
            ->where('r.is_canceled', 'N')->whereNotNull('r.equipment_idx')
            ->where('r.worked_at', '>=', $from)->where('r.worked_at', '<', $to)
            ->orderByDesc('r.worked_at')->orderByDesc('r.run_idx')
            ->get(['r.equipment_idx', 'r.qty', 'r.worked_at', 'r.operator_idx', 'w.wo_no', 'i.item_code', 'i.item_name', 'i.spec_unit', 'o.work_order_op_idx']);
        $names = User::namesFor($runs->pluck('operator_idx'));

        // 지금 진행 중 공정 ( 설비 지정 · 상태 RUN ) — 설비마다 하나 ( 가장 최근에 시작한 것 )
        $open = WorkOrderOp::with(['workOrder.item', 'process'])->where('status', 'RUN')->whereNotNull('equipment_idx')
            ->whereIn('equipment_idx', $equipments->pluck('equipment_idx'))
            ->orderByDesc('started_at')->get()->unique('equipment_idx')->keyBy('equipment_idx');

        $today = $runs->groupBy('equipment_idx');
        $stats = $equipments->mapWithKeys(function ($e) use ($today, $open, $names) {
            $rs   = $today[$e->equipment_idx] ?? collect();
            $last = $rs->first();
            $op   = $open[$e->equipment_idx] ?? null;
            $cur  = $op ? [
                'wo_no'  => $op->workOrder?->wo_no,
                'item'   => trim(($op->workOrder?->item?->item_code ?? '') . ' ' . ($op->workOrder?->item?->item_name ?? '')),
                'op'     => \MesCore\Support\OpSeq::name($op->seq, $op->isRmOut(), $op->process?->process_name),
                'qty'    => (float) $op->qty,
                'target' => (float) ($op->workOrder?->target_qty ?? 0),
                'unit'   => $op->workOrder?->item?->spec_unit,
            ] : ($last ? [
                'wo_no' => $last->wo_no, 'item' => trim(($last->item_code ?? '') . ' ' . ($last->item_name ?? '')), 'op' => null,
                'qty' => null, 'target' => null, 'unit' => $last->spec_unit,
            ] : null);
            return [$e->equipment_idx => [
                'today_qty'  => (float) $rs->sum('qty'),
                'today_runs' => $rs->count(),
                'last_at'    => $last ? substr((string) $last->worked_at, 11, 5) : null,
                'operator'   => $last ? ($names[$last->operator_idx] ?? null) : null,
                'current'    => $cur,
                'running'    => (bool) $op,
            ]];
        });

        return response()->json([
            'width'      => \MesCore\Config\Controllers\EquipmentController::LAYOUT_W,
            'height'     => \MesCore\Config\Controllers\EquipmentController::LAYOUT_H,
            'equipments' => $equipments,
            'boxes'      => $boxes,
            'stats'      => $stats,
            'now'        => now()->format('H:i'),
        ]);
    }
}
