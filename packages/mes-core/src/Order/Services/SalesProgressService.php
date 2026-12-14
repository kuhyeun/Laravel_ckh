<?php

namespace MesCore\Order\Services;

use MesCore\Config\Models\Item;
use MesCore\Order\Models\SalesOrderLine;
use MesCore\Production\Models\WorkOrder;
use MesCore\Quality\Models\Inspection;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

// 수주 진행 ( SAL-03 · 2002 수주진행관리 ) — 수주 줄마다 지시 · 자재 · 공정 · 출하검사 · 출하를 모은다 ( 조회만 )
//   목록 : 한 페이지의 줄을 한꺼번에 읽는다 ( forLines ) / 공정 상세 모달 : detail
//   원자재 입고 = 이 줄 작업지시에 출고된 자재 LOT 의 입고일 ( 수주 → 발주 연결 전까지 — docs/screens/30-수주.md §10 )
//   작업지시 하나가 여러 수주 줄을 담으면( 병합 ) 그 지시는 줄마다 같이 보인다
class SalesProgressService {

    // 단계 ( 앞 → 뒤 ) — 화면 orderCodes.js PROGRESS_STAGES 와 같은 값
    public const STAGES = ['NONE', 'DIRECTED', 'MATERIAL', 'PRODUCING', 'PRODUCED', 'SHIPPING', 'PARTIAL', 'DONE', 'CANCELED'];

    private const EPS = 0.000001;

    // 줄( SalesOrderLine 모음 ) → [ line_idx => 진행 값 ]
    public function forLines(Collection $lines): array {
        $lineIdxs = $lines->pluck('sales_order_line_idx')->filter()->unique()->values()->all();
        if (!$lineIdxs) return [];

        // 1) 줄 → 작업지시 ( 취소 제외 )
        $src = DB::table('work_order_source as s')
            ->join('work_order as w', 'w.work_order_idx', '=', 's.work_order_idx')
            ->whereIn('s.sales_order_line_idx', $lineIdxs)
            ->where('w.status', '!=', 'CANCELED')
            ->orderBy('w.wo_no')
            ->get(['s.sales_order_line_idx', 's.qty', 'w.work_order_idx', 'w.wo_no', 'w.status', 'w.rework_action_idx'])
            ->groupBy('sales_order_line_idx');
        $woIdxs = $src->flatten()->pluck('work_order_idx')->unique()->values()->all();

        // 2) 공정 · 3) 자재 필요 / 출고 · 4) 출고일과 그 LOT 의 입고일
        $ops = $mats = $issues = collect();
        if ($woIdxs) {
            $ops = DB::table('work_order_op as o')
                ->leftJoin('process as p', 'p.process_idx', '=', 'o.process_idx')
                ->whereIn('o.work_order_idx', $woIdxs)
                ->orderBy('o.seq')
                ->get(['o.work_order_idx', 'o.seq', 'o.status', 'p.process_name'])
                ->groupBy('work_order_idx');
            // 주 자재 기준 — 채운 정도 = 자기 출고 + 대체 출고 × ( 주 소요 ÷ 대체 소요 )
            $matRows = DB::table('work_order_material')->whereIn('work_order_idx', $woIdxs)
                ->get(['work_order_material_idx', 'work_order_idx', 'substitute_of_idx', 'qty_per', 'yield_qty', 'required_qty', 'issued_qty']);
            $per     = fn ($x) => \MesCore\Support\MaterialNeed::perUnit((float) $x->qty_per, $x->yield_qty);   // 생산 가능 수량이면 1 ÷ N ( 11-12 )
            $subsOf  = $matRows->whereNotNull('substitute_of_idx')->groupBy('substitute_of_idx');
            $mats    = $matRows->whereNull('substitute_of_idx')->groupBy('work_order_idx')->map(fn ($rows, $woIdx) => (object) [
                'work_order_idx' => $woIdx,
                'cnt'            => $rows->count(),
                'done_cnt'       => $rows->filter(fn ($m) => (float) $m->issued_qty
                    + ($subsOf[$m->work_order_material_idx] ?? collect())->sum(fn ($s) => $per($s) > 0 ? (float) $s->issued_qty * $per($m) / $per($s) : 0)
                    + self::EPS >= (float) $m->required_qty)->count(),
            ]);
            $issues = DB::table('stock_txn_line as l')
                ->join('stock_txn as t', 't.stock_txn_idx', '=', 'l.stock_txn_idx')
                ->leftJoin('lot', 'lot.lot_idx', '=', 'l.lot_idx')
                ->where('t.txn_type', 'ISSUE_WO')
                ->where('t.status', '!=', 'CANCELED')
                ->where('l.line_status', '!=', 'CANCELED')
                ->whereIn('l.work_order_idx', $woIdxs)
                ->groupBy('l.work_order_idx')
                ->get(['l.work_order_idx', DB::raw('MAX(t.occurred_at) as issued_at'), DB::raw('MAX(lot.in_at) as lot_in_at')])
                ->keyBy('work_order_idx');
        }

        // 4-2) 지시별 생산 입고 ( 지시가 여럿인 줄의 지시 행 — 11-12 )
        $made = $woIdxs ? DB::table('stock_txn_line as l')
            ->join('stock_txn as t', 't.stock_txn_idx', '=', 'l.stock_txn_idx')
            ->where('t.txn_type', 'IN_PRODUCTION')->where('t.status', '!=', 'CANCELED')->where('l.line_status', '!=', 'CANCELED')
            ->whereIn('l.work_order_idx', $woIdxs)
            ->groupBy('l.work_order_idx')->selectRaw('l.work_order_idx, SUM(l.qty) as qty')->pluck('qty', 'work_order_idx') : collect();

        // 5) 출하 ( 취소 제외 )
        $ships = DB::table('shipment_line as sl')
            ->join('shipment as sh', 'sh.shipment_idx', '=', 'sl.shipment_idx')
            ->whereIn('sl.sales_order_line_idx', $lineIdxs)
            ->where('sh.status', '!=', 'CANCELED')
            ->get(['sl.shipment_line_idx', 'sl.sales_order_line_idx', 'sl.qty', 'sl.inspect_status', 'sl.inspected_at', 'sh.status', 'sh.shipped_at'])
            ->groupBy('sales_order_line_idx');
        // 출하검사 결과 ( 12-03 ) — 줄마다 지금 판정의 검사 기록( 취소 제외 · 마지막 ) : PASS · PARTIAL( 부분 합격 ) · FAIL
        $slIdxs = $ships->flatten(1)->pluck('shipment_line_idx')->all();
        $inspResult = $slIdxs ? DB::table('inspection')->where('insp_type', 'SHIPPING')->where('ref_type', 'shipment_line')->where('is_canceled', 'N')
            ->whereIn('ref_idx', $slIdxs)->orderBy('inspection_idx')->pluck('result', 'ref_idx') : collect();   // 같은 줄은 마지막 것이 남는다
        // 출하검사 불량 폐기 ( 12-03 · SCRAP_INSP ) — 수주 줄마다 폐기한 수량 → 출하 가능에서 뺀다
        $scrapped = DB::table('stock_txn_line as l')->join('stock_txn as t', 't.stock_txn_idx', '=', 'l.stock_txn_idx')
            ->join('shipment_line as sl', 'sl.shipment_line_idx', '=', 'l.shipment_line_idx')
            ->where('t.txn_type', 'SCRAP_INSP')->where('t.status', 'DONE')->where('l.line_status', 'DONE')
            ->whereIn('sl.sales_order_line_idx', $lineIdxs)
            ->groupBy('sl.sales_order_line_idx')->selectRaw('sl.sales_order_line_idx, SUM(l.qty) as qty')->pluck('qty', 'sales_order_line_idx');

        $today = now()->toDateString();
        $out   = [];
        foreach ($lines as $line) {
            $id  = $line->sales_order_line_idx;
            $wos = $src->get($id, collect());
            $ids = $wos->pluck('work_order_idx')->all();

            // 자재
            $matCnt  = array_sum(array_map(fn ($w) => (int) ($mats[$w]->cnt ?? 0), $ids));
            $matDone = array_sum(array_map(fn ($w) => (int) ($mats[$w]->done_cnt ?? 0), $ids));
            $issuedAt = collect($ids)->map(fn ($w) => $issues[$w]->issued_at ?? null)->filter()->max();
            $lotInAt  = collect($ids)->map(fn ($w) => $issues[$w]->lot_in_at ?? null)->filter()->max();

            // 공정 : 지금 공정 = 진행 중인 첫 공정, 없으면 남은 첫 공정
            $allOps  = collect($ids)->flatMap(fn ($w) => $ops->get($w, collect()));
            $opDone  = $allOps->where('status', 'DONE')->count();
            $current = $allOps->firstWhere('status', 'RUN') ?? $allOps->firstWhere('status', 'WAIT');

            // 출하검사 : 불합격 > 대기 > 부분 합격 > 합격 ( 12-03 · 판정은 검사 기록의 결과 — 부분 합격도 줄은 PASS 라 기록으로 본다 )
            $sl      = $ships->get($id, collect());
            $judged  = $sl->filter(fn ($x) => $x->inspect_status && $x->inspect_status !== 'NONE')
                ->map(fn ($x) => ['idx' => (int) $x->shipment_line_idx, 'at' => (string) $x->inspected_at,
                    'v' => $x->inspect_status === 'WAIT' ? 'WAIT' : ($inspResult[$x->shipment_line_idx] ?? $x->inspect_status)]);
            $shipInsp = collect(['FAIL', 'WAIT', 'PARTIAL', 'PASS'])->first(fn ($v) => $judged->contains('v', $v)) ?? 'NONE';
            $inspLine = $judged->where('v', $shipInsp)->sortByDesc('at')->first()['idx'] ?? null;   // 누르면 열 출하 줄
            $pending  = (float) $sl->where('status', 'WAIT')->sum('qty');
            $shippedAt = $sl->where('status', 'DONE')->pluck('shipped_at')->filter()->max();

            $woDone = $wos->where('status', 'DONE')->count();
            $row = [
                'wo_count'         => $wos->count(),
                'wo_done'          => $woDone,
                'wo_label'         => $wos->isEmpty() ? '' : $wos->first()->wo_no . ($wos->count() > 1 ? ' 외 ' . ($wos->count() - 1) . '건' : ''),
                'directed_qty'     => (float) $wos->whereNull('rework_action_idx')->sum('qty'),   // 부적합품 재생산 제외 ( 12-09 )
                'mat_count'        => $matCnt,
                'mat_done'         => $matDone,
                'mat_in_at'        => $lotInAt ? substr($lotInAt, 0, 10) : null,
                'mat_out_at'       => $issuedAt ? substr($issuedAt, 0, 10) : null,
                'op_total'         => $allOps->count(),
                'op_done'          => $opDone,
                'op_current'       => $current?->process_name,
                'op_state'         => $allOps->isEmpty() ? 'NONE' : ($current ? $current->status : 'DONE'),
                'produced_qty'     => (float) $line->produced_qty,
                'ship_insp'        => $shipInsp,
                'ship_insp_at'     => $shipInsp === 'NONE' ? null : (substr((string) $sl->pluck('inspected_at')->filter()->max(), 0, 10) ?: null),
                'ship_insp_line_idx' => $inspLine,
                'scrapped_qty'     => (float) ($scrapped[$id] ?? 0),   // 출하검사 불량 폐기 ( 12-03 )
                'pending_ship_qty' => $pending,
                'shipped_qty'      => (float) $line->shipped_qty,
                'repair_qty'       => (float) $line->repair_qty,   // 공정 중 현물 전환 ( 12-14 )
                'shipped_at'       => $shippedAt ? substr($shippedAt, 0, 10) : null,
                'late'             => $line->line_status === 'OPEN' && $line->due_date && $line->due_date->toDateString() < $today,
            ];
            // 지시가 여럿이면 지시마다 한 행 ( 수주 진행 화면이 줄 아래로 펼친다 — 11-11 회의 '각 지시별 수량' )
            $row['wos'] = $wos->count() < 2 ? [] : $wos->map(function ($w) use ($ops, $mats, $issues, $made) {
                $wOps = $ops->get($w->work_order_idx, collect());
                $cur  = $wOps->firstWhere('status', 'RUN') ?? $wOps->firstWhere('status', 'WAIT');
                return [
                    'work_order_idx' => (int) $w->work_order_idx,
                    'wo_no'          => $w->wo_no,
                    'wo_status'      => $w->status,
                    'wo_qty'         => (float) $w->qty,   // 이 줄에서 지시에 담은 수량
                    'wo_made'        => (float) ($made[$w->work_order_idx] ?? 0),
                    'mat_count'      => (int) ($mats[$w->work_order_idx]->cnt ?? 0),
                    'mat_done'       => (int) ($mats[$w->work_order_idx]->done_cnt ?? 0),
                    'mat_out_at'     => ($at = $issues[$w->work_order_idx]->issued_at ?? null) ? substr($at, 0, 10) : null,
                    'op_total'       => $wOps->count(),
                    'op_done'        => $wOps->where('status', 'DONE')->count(),
                    'op_current'     => $cur?->process_name,
                    'op_state'       => $wOps->isEmpty() ? 'NONE' : ($cur ? $cur->status : 'DONE'),
                ];
            })->values()->all();
            $row['stage'] = $this->stage($line, $row, $allOps);
            $out[$id] = $row;
        }
        return $out;
    }

    private function stage(SalesOrderLine $line, array $p, Collection $ops): string {
        if ($line->line_status === 'CANCELED') return 'CANCELED';
        if ($line->line_status === 'DONE') return 'DONE';
        if ($p['pending_ship_qty'] > self::EPS) return 'SHIPPING';
        if ($p['shipped_qty'] > self::EPS) return 'PARTIAL';
        if (($p['wo_count'] && $p['wo_done'] === $p['wo_count']) || (float) $line->produced_qty + self::EPS >= (float) $line->qty) return 'PRODUCED';
        if ($ops->whereIn('status', ['RUN', 'DONE'])->isNotEmpty()) return 'PRODUCING';
        if ($p['mat_out_at']) return 'MATERIAL';
        if ($p['wo_count']) return 'DIRECTED';
        return 'NONE';
    }

    // 공정 상세 모달 : 작업지시별 공정 · 자재 · 출하
    public function detail(SalesOrderLine $line): array {
        $progress = $this->forLines(collect([$line]))[$line->sales_order_line_idx] ?? [];

        $woIdxs = DB::table('work_order_source')->where('sales_order_line_idx', $line->sales_order_line_idx)->pluck('work_order_idx');
        $wos = WorkOrder::with(['ops.process', 'materials.childItem:item_idx,item_code,item_name,spec,material,spec_unit', 'lot:lot_idx,lot_no,lot_title'])
            ->whereIn('work_order_idx', $woIdxs)
            ->where('status', '!=', 'CANCELED')
            ->orderBy('wo_no')
            ->get();
        $srcQty = DB::table('work_order_source')->where('sales_order_line_idx', $line->sales_order_line_idx)->pluck('qty', 'work_order_idx');

        // 공정 검사 ( 취소 제외 ) — 공정별 마지막 판정 · 초중종 단계
        $opIdxs = $wos->flatMap(fn ($w) => $w->ops->pluck('work_order_op_idx'))->all();
        $insps  = $opIdxs
            ? Inspection::where('ref_type', 'work_order_op')->whereIn('ref_idx', $opIdxs)->where('is_canceled', 'N')
                ->orderBy('inspected_at')->orderBy('inspection_idx')->get()->groupBy('ref_idx')
            : collect();

        $issues = $wos->isEmpty() ? collect() : DB::table('stock_txn_line as l')
            ->join('stock_txn as t', 't.stock_txn_idx', '=', 'l.stock_txn_idx')
            ->where('t.txn_type', 'ISSUE_WO')->where('t.status', '!=', 'CANCELED')->where('l.line_status', '!=', 'CANCELED')
            ->whereIn('l.work_order_idx', $wos->pluck('work_order_idx'))
            ->groupBy('l.work_order_material_idx')
            ->get(['l.work_order_material_idx', DB::raw('MAX(t.occurred_at) as issued_at')])
            ->keyBy('work_order_material_idx');

        $fmt = fn ($dt) => $dt ? substr((string) $dt, 0, 16) : null;
        // 공정 시작 · 완료 = 실적 · 기록에 넣은 시각 ( 12-03 · 전 : 버튼 누른 시각 started_at · done_at )
        $spans = app(\MesCore\Production\Services\OpSpanService::class)->spans($wos->flatMap(fn ($w) => $w->ops));

        $workOrders = $wos->map(fn (WorkOrder $w) => [
            'work_order_idx' => $w->work_order_idx,
            'wo_no'          => $w->wo_no,
            'status'         => $w->status,
            'target_qty'     => (float) $w->target_qty,
            'source_qty'     => (float) ($srcQty[$w->work_order_idx] ?? 0),
            'start_date'     => $w->start_date?->toDateString(),
            'due_date'       => $w->due_date?->toDateString(),
            'lot_no'         => $w->lot?->lot_no,
            'ops'            => $w->ops->map(function ($o) use ($insps, $fmt, $spans) {
                $list  = $insps->get($o->work_order_op_idx, collect());
                $final = $list->where('insp_type', 'PROCESS')->last();
                return [
                    'seq'           => $o->seq,
                    'seq_label'     => \MesCore\Support\OpSeq::label($o->seq, $o->isRmOut()),   // 원자재출고 = M · 나머지 010 ( 11-26 )
                    'process_name'  => $o->process?->process_name,
                    'is_inspection' => $o->isInspectionOp() || $o->isIflOp(),
                    'status'        => $o->status,
                    'started_at'    => $o->status === 'WAIT' ? null : $fmt($spans[$o->work_order_op_idx]['start'] ?? null),
                    'done_at'       => $o->status === 'DONE' ? $fmt($spans[$o->work_order_op_idx]['end'] ?? $o->done_at) : null,
                    'qty'           => (float) $o->qty,
                    'short_qty'     => (float) $o->short_qty,
                    'short_reason'  => $o->short_reason,
                    'insp'          => $final ? [
                        'result'       => $final->result,
                        'pass_qty'     => (float) $final->pass_qty,
                        'fail_qty'     => (float) $final->fail_qty,
                        'inspected_at' => $fmt($final->inspected_at),
                    ] : null,
                    'stages'        => $list->filter(fn ($i) => str_starts_with((string) $i->insp_type, 'IFL_'))
                        ->map(fn ($i) => ['stage' => substr($i->insp_type, 4), 'result' => $i->result])->values()->all(),
                ];
            })->values()->all(),
            'materials'      => $w->materials->map(fn ($m) => [
                'item_label'   => Item::labelOf($m->childItem),
                'item_spec'    => $m->childItem?->spec,
                'spec_unit'    => $m->childItem?->spec_unit,
                'required_qty' => (float) $m->required_qty,
                'issued_qty'   => (float) $m->issued_qty,
                'returned_qty' => (float) $m->returned_qty,
                'issued_at'    => $fmt($issues[$m->work_order_material_idx]->issued_at ?? null),
            ])->values()->all(),
        ])->values()->all();

        $shipments = DB::table('shipment_line as sl')
            ->join('shipment as sh', 'sh.shipment_idx', '=', 'sl.shipment_idx')
            ->where('sl.sales_order_line_idx', $line->sales_order_line_idx)
            ->where('sh.status', '!=', 'CANCELED')
            ->orderBy('sh.shipment_no')
            ->get(['sh.shipment_no', 'sh.status', 'sh.plan_date', 'sh.shipped_at', 'sl.shipment_line_idx', 'sl.qty', 'sl.inspect_status', 'sl.inspected_at']);
        $res = $shipments->isEmpty() ? collect() : DB::table('inspection')->where('insp_type', 'SHIPPING')->where('ref_type', 'shipment_line')->where('is_canceled', 'N')
            ->whereIn('ref_idx', $shipments->pluck('shipment_line_idx'))->orderBy('inspection_idx')->pluck('result', 'ref_idx');
        $shipments = $shipments
            ->map(fn ($s) => [
                'shipment_no'    => $s->shipment_no,
                'status'         => $s->status,
                'plan_date'      => $s->plan_date ? substr($s->plan_date, 0, 10) : null,
                'shipped_at'     => $fmt($s->shipped_at),
                'qty'            => (float) $s->qty,
                'shipment_line_idx' => (int) $s->shipment_line_idx,
                'inspect_status' => in_array($s->inspect_status, ['PASS', 'FAIL'], true) ? ($res[$s->shipment_line_idx] ?? $s->inspect_status) : $s->inspect_status,   // 부분 합격 = PARTIAL ( 12-03 )
                'inspected_at'   => $fmt($s->inspected_at),
            ])->all();

        return ['progress' => $progress, 'work_orders' => $workOrders, 'shipments' => $shipments];
    }
}
