<?php

namespace MesCore\Quality\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use MesCore\Http\Controller;
use MesCore\Http\Concerns\RespondsWithList;
use MesCore\Http\Concerns\SearchesKeyword;
use MesCore\Menu\Services\MenuPermissionService;
use MesCore\Quality\Models\NonconformAction;
use MesCore\Quality\Services\DefectQuery;
use MesCore\Quality\Services\NonconformService;

// 부적합품 처리 ( 12-09 · 품질관리 6012 — Quality/NonconformManage )
//   재생산( 새로 생산 · 재작업 )은 여기서 저장하지 않는다 — 작업지시 · 생산계획 등록 창이 rework 를 같이 보낸다 ( 그 화면의 쓰기 권한도 필요 )
class NonconformController extends Controller {
    use SearchesKeyword, RespondsWithList;

    public function __construct(private NonconformService $service, private MenuPermissionService $perms) {}

    public function list(Request $request) {
        $v = $request->validate([
            'from'      => 'nullable|date_format:Y-m-d',
            'to'        => 'nullable|date_format:Y-m-d|after_or_equal:from',
            'keyword'   => 'nullable|string|max:100',
            'insp_type' => 'nullable|in:PROCESS,SHIPPING',
            'state'     => 'nullable|in:WAIT,DONE',
        ], [], ['from' => '시작일', 'to' => '종료일']);

        $q = $this->base()->orderByDesc('d.occurred_at')->orderByDesc('d.defect_idx');
        if (!empty($v['from'])) $q->where('d.occurred_at', '>=', $v['from'] . ' 00:00:00');
        if (!empty($v['to']))   $q->where('d.occurred_at', '<=', $v['to'] . ' 23:59:59');
        if (!empty($v['insp_type'])) $q->whereIn('d.insp_type', $v['insp_type'] === 'PROCESS' ? ['PROCESS', 'SUBCON'] : ['SHIPPING']);
        if (!empty($v['state'])) $q->whereRaw('d.qty - COALESCE(act.done, 0) ' . ($v['state'] === 'WAIT' ? '>' : '<=') . ' 0.000001');
        $this->applyKeyword($q, $v['keyword'] ?? null, DefectQuery::keywordFields() + [
            'ref_no' => fn ($q, $kw) => $q->where(fn ($o) => $o->where('w.wo_no', 'like', $kw)->orWhere('s.shipment_no', 'like', $kw)),
        ]);
        return $this->listResponse($request, $q, [
            'occurred_at' => 'd.occurred_at', 'item_code' => 'it.item_code', 'qty' => 'd.qty', 'defect_type' => 'd.defect_type_code',
        ], 'rows', fn ($r) => $this->row($r));
    }

    public function show(int $defectIdx) {
        $r = $this->base()->where('d.defect_idx', $defectIdx)->addSelect('d.item_idx')->first();
        if (!$r) {
            return response()->json(['message' => 'NotFound'], 404);
        }
        $live    = NonconformService::live()->where('a.defect_idx', $defectIdx)->pluck('a.action_idx')->flip();
        $actions = DB::table('nonconform_action as a')
            ->leftJoin('work_order as w', 'w.work_order_idx', '=', 'a.work_order_idx')
            ->leftJoin('production_plan as p', 'p.production_plan_idx', '=', 'a.production_plan_idx')
            ->leftJoin('account_member as u', 'u.account_idx', '=', 'a.create_account_idx')
            ->where('a.defect_idx', $defectIdx)->orderBy('a.action_idx')
            ->get(['a.*', 'w.wo_no', 'w.sheet_idx', 'w.status as wo_status', 'p.plan_no', 'u.user_name', 'u.user_id']);
        $starts  = NonconformService::startNames($actions);   // 재작업 시작 공정 ( 12-21 )
        $actions = $actions->map(fn ($a) => [
                'action_idx' => (int) $a->action_idx, 'action' => $a->action, 'qty' => (float) $a->qty,
                'label' => NonconformAction::ACTIONS[$a->action] . (!empty($starts[$a->action_idx]) ? " ( {$starts[$a->action_idx]}부터 )" : ''),
                'wo_no' => $a->wo_no, 'sheet_idx' => $a->sheet_idx, 'work_order_idx' => $a->work_order_idx, 'wo_status' => $a->wo_status,
                'production_plan_idx' => $a->plan_no ? (int) $a->production_plan_idx : null, 'plan_no' => $a->plan_no,
                'remark' => $a->remark, 'by' => $a->user_name ?: $a->user_id, 'at' => substr((string) $a->create_datetime, 0, 16), 'live' => $live->has($a->action_idx),
            ]);
        $defect = \MesCore\Quality\Models\Defect::find($defectIdx);
        // 재작업 ( 12-21 ) : 원래 작업지시 공정 — 시작 공정 고르기 · 고른 공정 ~ 끝을 작업지시 창에 채운다
        $rw = $this->service->reworkStarts($defect);
        return response()->json([
            'rework_ops'     => $rw['ops']->map(fn ($o) => [
                'work_order_op_idx' => (int) $o->work_order_op_idx, 'name' => \MesCore\Support\OpSeq::name($o->seq, $o->isRmOut(), $o->process?->process_name),
                'can_start' => $rw['starts']->contains('work_order_op_idx', $o->work_order_op_idx),
                // 작업지시 창 공정 행 ( 새 지시의 공정 — 설비 · 검사 설정은 원래 지시 그대로 · 작업자 · 기간은 비움 )
                'process_idx' => (int) $o->process_idx, 'routing_line_idx' => $o->routing_line_idx, 'equipment_idx' => $o->equipment_idx,
                'crews' => $o->equipment_idx ? [['equipment_idx' => (int) $o->equipment_idx, 'worker_idxs' => []]] : [],
                'cycle_time_sec' => (float) $o->cycle_time_sec, 'insp_first' => $o->insp_first, 'insp_middle' => $o->insp_middle, 'insp_last' => $o->insp_last,
                'pre_approve_min' => (int) $o->pre_approve_min,
            ])->values(),
            'rework_default' => $rw['default'],
            'defect'  => $this->row($r) + ['item_idx' => (int) $r->item_idx],
            'actions' => $actions,
            'orders'  => $this->service->orderLines($defect)->map(fn ($l) => [
                'sales_order_line_idx' => (int) $l->sales_order_line_idx, 'order_no' => $l->order->order_no, 'line_no' => $l->line_no,
                'partner_name' => $l->order->partner?->partner_name, 'due_date' => $l->due_date?->toDateString(), 'order_qty' => (float) $l->qty,
            ])->values(),
            // 재생산 단추 — 저장은 그 화면의 쓰기 권한
            'can_wo'   => $this->perms->canPageForMe('Production/WorkOrderManage', 'can_write'),
            'can_plan' => $this->perms->canPageForMe('Production/ProductionPlan', 'can_write'),
        ]);
    }

    public function scrap(Request $request) {
        $v = $request->validate(['defect_idx' => 'required|integer', 'qty' => 'required|numeric|gt:0|max:999999999999', 'remark' => 'nullable|string|max:200'], ['qty.gt' => '수량은 0보다 커야 합니다.'], ['qty' => '수량', 'remark' => '사유']);
        $this->service->scrap((int) $v['defect_idx'], (float) $v['qty'], $v['remark'] ?? null);
        return response()->json(['message' => 'Success']);
    }

    public function cancel(Request $request) {
        $v = $request->validate(['action_idx' => 'required|integer']);
        $this->service->cancel((int) $v['action_idx']);
        return response()->json(['message' => 'Success']);
    }

    // ---- 내부 ----

    private function base() {
        $act = NonconformService::live()->groupBy('a.defect_idx')
            ->selectRaw("a.defect_idx, SUM(a.qty) AS done, SUM(IF(a.action='SCRAP', a.qty, 0)) AS scrap, SUM(IF(a.action='REMAKE', a.qty, 0)) AS remake, SUM(IF(a.action='REWORK', a.qty, 0)) AS rework, SUM(IF(a.action='CLOSED', a.qty, 0)) AS closed");
        return DefectQuery::base()->leftJoinSub($act, 'act', 'act.defect_idx', '=', 'd.defect_idx')
            ->addSelect(['act.done', 'act.scrap', 'act.remake', 'act.rework', 'act.closed'])
            ->whereIn('d.insp_type', NonconformService::INSP_TYPES)->where('d.is_canceled', 'N')
            ->where(fn ($w) => $w->whereNull('i.insp_type')->orWhere('i.insp_type', 'not like', 'IFL\_%'));
    }

    private function row($r): array {
        return DefectQuery::row($r) + [
            'remaining' => max(0, round((float) $r->qty - (float) $r->done, 6)),
            'scrap' => (float) $r->scrap, 'remake' => (float) $r->remake, 'rework' => (float) $r->rework, 'closed' => (float) $r->closed,   // repair 는 12-09 재설계로 뺐다 ( 남아 있던 칸 정리 · 12-21 )
        ];
    }
}
