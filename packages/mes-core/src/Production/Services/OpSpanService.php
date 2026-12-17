<?php

namespace MesCore\Production\Services;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use MesCore\Production\Models\WorkOrderOp;

/**
 * 공정의 실제 기간 ( 12-03 ) — 시스템이 버튼을 누른 시각이 아니라 실적 · 기록에 넣은 시각
 *   생산( 수량 ) 공정 : 실적( 취소 제외 ) — 시작 = MIN( 시작 일시 · 없으면 작업 일시 ) · 끝 = MAX( 작업 일시 )
 *   검사 공정 · 초중종 : 공정검사 기록( 취소 제외 )의 검사 시작 ~ 종료( 12-17 · 없으면 검사 일시 )
 *   원자재출고 : 그 지시의 자재 출고( 취소 제외 ) 일시
 *   기록이 하나도 없으면 공정의 시작 · 완료 시각( started_at · done_at — 버튼 누른 시각 )
 *   — 수주진행관리 공정 상세 · 생산일정관리 · 생산실적현황 [일정] 이 같은 값을 쓴다
 *   ( 전 : 실적 시각을 손으로 7 ~ 8일로 고쳐도 화면마다 버튼 누른 날 · 작업 일시만 보여 서로 달랐다 )
 */
class OpSpanService {

    /**
     * @param Collection<WorkOrderOp> $ops  process 를 함께 읽은 공정들
     * @return array<int, array{start: ?string, end: ?string}>  'Y-m-d H:i:s' · 공정 번호 → 기간
     */
    public function spans(Collection $ops): array {
        $ids = $ops->pluck('work_order_op_idx')->all();
        if (!$ids) return [];

        $runs = DB::table('work_order_op_run')->where('is_canceled', 'N')->whereIn('work_order_op_idx', $ids)
            ->groupBy('work_order_op_idx')
            ->selectRaw('work_order_op_idx, MIN(COALESCE(started_at, worked_at)) AS s, MAX(worked_at) AS e')
            ->get()->keyBy('work_order_op_idx');
        $insps = DB::table('inspection')->where('ref_type', 'work_order_op')->where('is_canceled', 'N')->whereIn('ref_idx', $ids)
            ->groupBy('ref_idx')
            ->selectRaw('ref_idx, MIN(COALESCE(started_at, inspected_at)) AS s, MAX(COALESCE(ended_at, inspected_at)) AS e')
            ->get()->keyBy('ref_idx');
        $rmWos = $ops->filter(fn (WorkOrderOp $o) => $o->isRmOut())->pluck('work_order_idx')->unique()->values()->all();
        $issues = $rmWos ? DB::table('stock_txn_line as l')->join('stock_txn as t', 't.stock_txn_idx', '=', 'l.stock_txn_idx')
            ->where('t.txn_type', 'ISSUE_WO')->where('t.status', '!=', 'CANCELED')->where('l.line_status', '!=', 'CANCELED')
            ->whereIn('l.work_order_idx', $rmWos)
            ->groupBy('l.work_order_idx')
            ->selectRaw('l.work_order_idx, MIN(t.occurred_at) AS s, MAX(t.occurred_at) AS e')
            ->get()->keyBy('work_order_idx') : collect();

        $out = [];
        foreach ($ops as $o) {
            $rec = $runs[$o->work_order_op_idx] ?? null;
            if (!$rec) $rec = $insps[$o->work_order_op_idx] ?? null;   // 검사 공정 · 초중종만 기록이 있다
            if (!$rec && $o->isRmOut()) $rec = $issues[$o->work_order_idx] ?? null;
            $out[$o->work_order_op_idx] = $rec
                ? ['start' => (string) $rec->s, 'end' => (string) $rec->e]
                : ['start' => $o->started_at?->format('Y-m-d H:i:s'), 'end' => $o->done_at?->format('Y-m-d H:i:s')];
        }
        return $out;
    }
}
