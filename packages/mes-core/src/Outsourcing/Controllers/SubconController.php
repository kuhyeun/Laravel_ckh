<?php

namespace MesCore\Outsourcing\Controllers;

use MesCore\Http\Controller;
use MesCore\Http\Concerns\SearchesKeyword;
use MesCore\Http\Concerns\RespondsWithList;
use MesCore\Auth\Models\User;
use MesCore\Config\Models\Partner;
use MesCore\Config\Models\Warehouse;
use MesCore\Production\Models\WorkOrder;
use MesCore\Production\Models\WorkOrderOp;
use MesCore\Production\Services\OpResultService;
use MesCore\Outsourcing\Services\SubconService;
use MesCore\Quality\Services\DefectService;
use MesCore\Support\DateEdit;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

// 외주관리 ( 14000 ) — 외주 출고 14002 · 외주 입고 14003 · 외주 품질검사 14004 · 외주 이력관리 14005 ( SubconService )
//   목록( 출고 · 입고 · 이력 )은 서버 페이징 · 정렬 · 엑셀 전체( RespondsWithList ) — 전에는 기간을 넓히면 전부 내려받았다
//   품목 외주 ( 11-26 · SubconItemService ) : 작업지시 · 공정이 없는 출고 — 품목 = 출고 품목 · 공정 칸 = 작업 내용 · kind ITEM
class SubconController extends Controller {
    use SearchesKeyword, RespondsWithList;

    const ISSUE_SORTABLE   = ['issue_no', 'issued_at', 'partner_name', 'wo_no', 'item_code', 'item_spec' => 'i.spec', 'process_name', 'qty', 'amount', 'received', 'issuer_name'];
    const RECEIPT_SORTABLE = ['receipt_no', 'received_at', 'done_at', 'issue_no', 'partner_name', 'wo_no', 'item_code', 'process_name', 'r_qty', 'pass_qty', 'fail_qty', 'r_status', 'inspector_name'];
    const HISTORY_SORTABLE = ['at', 'kind', 'doc_no', 'partner_name', 'wo_no', 'item_code', 'process_name', 'move_qty'];

    private ?string $tie = null;   // 열 정렬 때 같은 값끼리의 순서 — 목록마다 다르다

    protected function listTieBreaker(): ?string {
        return $this->tie;
    }

    const CANDIDATE_LIMIT = 500;   // 출고 대상( 끝나지 않은 외주 공정 ) 상한 — 넘으면 검색어로 좁힌다

    public function __construct(private SubconService $subcon) {}

    // ---- 선택지 ----

    public function formData(\MesCore\Menu\Services\MenuPermissionService $permissions) {
        return response()->json([
            'op_result_url'     => $permissions->canPageForMe('Production/OpResult', 'can_read')
                ? \MesCore\Menu\Models\Menu::where('page_component', 'Production/OpResult')->orderByRaw("read_only = 'N' DESC")->value('url_path') : null,
            'partners'          => Partner::where('is_subcon', 'Y')->where('is_use', 'Y')->orderBy('partner_name')->forPicker()->get(),
            'warehouses'        => Warehouse::options(),
            'inspection_on'     => $this->subcon->inspectionOn(),
            'inspectors'        => User::pickable()->orderBy('user_name')->get(['account_idx', 'user_id', 'user_name']),
            'me'                => User::pickableMe(),
            'now'               => now()->format('Y-m-d\TH:i'),
            'can_material'      => $permissions->canPageForMe('Production/MaterialIssue', 'can_write'),   // 외주 출고 창의 [자재 출고] ( 11-24 )
        ]);
    }

    // ---- 외주 출고 ----

    // 출고 대상 : 대기 · 진행 중 지시의 끝나지 않은 외주 공정 ( 출고 가능 = 기준 − 이미 출고 )
    //   with_items=1 ( 외주 출고 화면 ) : 품목 외주 발주 줄 중 출고가 발주보다 적은 것도 ( kind ITEM · 11-26 ) — 외주 발주의 줄 고르기에는 넣지 않는다
    public function candidates(Request $request, OpResultService $results) {
        $v = $request->validate(['keyword' => 'nullable|string|max:100', 'search_field' => 'nullable|string|max:30', 'with_items' => 'nullable|boolean']);
        $q = WorkOrderOp::query()->from('work_order_op as op')
            ->join('process as p', 'p.process_idx', '=', 'op.process_idx')
            ->join('work_order as wo', 'wo.work_order_idx', '=', 'op.work_order_idx')
            ->join('item as i', 'i.item_idx', '=', 'wo.item_idx')
            ->where('p.process_type', 'SUBCON')->whereIn('wo.status', ['WAIT', 'RUN'])->where('op.status', '!=', 'DONE');
        $this->keyword($q, $v);
        $opIdxs = $q->orderBy('wo.wo_no')->orderBy('op.seq')->limit(self::CANDIDATE_LIMIT)->pluck('op.work_order_op_idx');

        // 지시 · 공정 · 출고 합계를 한꺼번에 읽는다 ( 전에는 지시마다 · 공정마다 따로 읽었다 )
        $mineByWo = WorkOrderOp::whereIn('work_order_op_idx', $opIdxs)->get(['work_order_op_idx', 'work_order_idx'])->groupBy('work_order_idx');
        $woIds    = $mineByWo->keys()->all();
        $wos      = WorkOrder::with('item')->whereIn('work_order_idx', $woIds)->get()->keyBy('work_order_idx');
        $opsByWo  = WorkOrderOp::with('process')->whereIn('work_order_idx', $woIds)->orderBy('seq')->get()->groupBy('work_order_idx');
        $issuedBy = DB::table('subcon_issue')->whereIn('work_order_op_idx', $opIdxs)->where('is_canceled', 'N')
            ->groupBy('work_order_op_idx')->selectRaw('work_order_op_idx, SUM(qty) as n')->pluck('n', 'work_order_op_idx');
        // 외주 발주 ( 11-23 ) : 공정마다 발주 합 · 발주 줄( 취소 아닌 발주 ) — 외주 출고 창에서 그 발주로 출고할 수 있게
        $orderLines = DB::table('subcon_order_line as l')->join('subcon_order as o', 'o.subcon_order_idx', '=', 'l.subcon_order_idx')
            ->whereIn('l.work_order_op_idx', $opIdxs)->where('o.status', '!=', 'CANCELED')
            ->get(['l.subcon_order_line_idx', 'l.work_order_op_idx', 'l.qty', 'l.unit_price', 'o.order_no', 'o.partner_idx'])->groupBy('work_order_op_idx');
        $lineIssued = DB::table('subcon_issue')->whereIn('subcon_order_line_idx', $orderLines->flatten()->pluck('subcon_order_line_idx'))->where('is_canceled', 'N')
            ->groupBy('subcon_order_line_idx')->selectRaw('subcon_order_line_idx, SUM(qty) as n')->pluck('n', 'subcon_order_line_idx');

        $rows = [];
        foreach ($mineByWo as $woIdx => $mine) {
            $wo  = $wos[$woIdx];
            $ops = $opsByWo[$woIdx];
            foreach ($mine as $o) {
                $op = $ops->firstWhere('work_order_op_idx', $o->work_order_op_idx);
                $av = $this->subcon->available($wo, $ops, $op, (float) ($issuedBy[$op->work_order_op_idx] ?? 0));
                $prev = $ops->filter(fn ($x) => $x->seq < $op->seq && ($x->isQtyOp() || $x->isInspectionOp()))->last();
                $rows[] = [
                    'kind'              => 'OP',
                    'work_order_op_idx' => $op->work_order_op_idx,
                    'work_order_idx'    => $wo->work_order_idx,
                    'wo_no'             => $wo->wo_no,
                    'wo_status'         => $wo->status,
                    'item_code'         => $wo->item?->item_code,
                    'item_name'         => $wo->item?->item_name,
                    'item_spec'         => $wo->item?->spec,
                    'spec_unit'         => $wo->item?->spec_unit,
                    'process_name'      => $op->process?->process_name,
                    'default_partner_idx' => $op->process?->default_partner_idx,   // 공정의 기본 외주처 ( 11-25 ) — 외주처가 비어 있으면 채운다
                    'prev_label'        => $prev ? $prev->process?->process_name : '지시 수량',
                    'target_qty'        => (float) $wo->target_qty,
                    'base_qty'          => $av['base'],
                    'issued_qty'        => $av['issued'],
                    'available_qty'     => $av['available'],
                    'is_last'           => $results->receivesOnRun($ops, $op),
                    'lot_mode'          => $wo->lot_mode,   // RUN = 내보낼 LOT 를 고른다 ( 실적LOT-설계 )
                    'ordered_qty'       => (float) ($orderLines[$op->work_order_op_idx] ?? collect())->sum('qty'),
                    'order_lines'       => ($orderLines[$op->work_order_op_idx] ?? collect())->map(fn ($x) => [
                        'subcon_order_line_idx' => (int) $x->subcon_order_line_idx, 'order_no' => $x->order_no, 'partner_idx' => (int) $x->partner_idx,
                        'qty' => (float) $x->qty, 'unit_price' => (float) $x->unit_price, 'issued_qty' => (float) ($lineIssued[$x->subcon_order_line_idx] ?? 0),
                    ])->values(),
                ];
            }
        }
        if (filter_var($v['with_items'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            $rows = array_merge($rows, $this->itemCandidates($v));
        }
        return response()->json(['rows' => $rows]);
    }

    // 품목 외주 출고 대상 ( 11-26 ) : 취소 안 된 품목 외주 발주 줄 · 출고 < 발주
    private function itemCandidates(array $v): array {
        if (($v['search_field'] ?? '') === 'wo_no' && trim((string) ($v['keyword'] ?? '')) !== '') return [];
        $q = DB::table('subcon_order_line as l')->join('subcon_order as o', 'o.subcon_order_idx', '=', 'l.subcon_order_idx')
            ->join('item as i', 'i.item_idx', '=', 'l.item_idx')
            ->leftJoinSub(DB::table('subcon_issue')->where('is_canceled', 'N')->whereNotNull('subcon_order_line_idx')->groupBy('subcon_order_line_idx')
                ->selectRaw('subcon_order_line_idx, SUM(qty) as n'), 'si', 'si.subcon_order_line_idx', '=', 'l.subcon_order_line_idx')
            ->where('o.order_kind', 'ITEM')->where('o.status', '!=', 'CANCELED')
            ->whereRaw('l.qty - COALESCE(si.n, 0) > 0.000001');
        $this->applyKeyword($q, $v['keyword'] ?? null, [
            'item_code' => fn ($q, $kw) => $q->where('i.item_code', 'like', $kw),
            'item_name' => fn ($q, $kw) => $q->where('i.item_name', 'like', $kw),
        ]);
        return $q->orderBy('o.order_no')->orderBy('l.line_no')->limit(self::CANDIDATE_LIMIT)
            ->get(['l.subcon_order_line_idx', 'l.item_idx', 'l.work_name', 'l.qty', 'l.unit_price', 'o.order_no', 'o.partner_idx',
                'i.item_code', 'i.item_name', 'i.spec as item_spec', 'i.spec_unit', DB::raw('COALESCE(si.n, 0) as issued')])
            ->map(fn ($r) => [
                'kind' => 'ITEM', 'work_order_op_idx' => null, 'work_order_idx' => null, 'wo_no' => null, 'wo_status' => null,
                'item_idx' => (int) $r->item_idx, 'item_code' => $r->item_code, 'item_name' => $r->item_name, 'item_spec' => $r->item_spec, 'spec_unit' => $r->spec_unit,
                'process_name' => $r->work_name, 'work_name' => $r->work_name, 'default_partner_idx' => (int) $r->partner_idx,
                'prev_label' => $r->order_no, 'target_qty' => (float) $r->qty, 'base_qty' => (float) $r->qty, 'issued_qty' => (float) $r->issued,
                'available_qty' => max(0, (float) $r->qty - (float) $r->issued), 'is_last' => false, 'lot_mode' => null, 'ordered_qty' => (float) $r->qty,
                'order_no' => $r->order_no,
                'order_line' => ['subcon_order_line_idx' => (int) $r->subcon_order_line_idx, 'order_no' => $r->order_no, 'partner_idx' => (int) $r->partner_idx,
                    'qty' => (float) $r->qty, 'unit_price' => (float) $r->unit_price, 'issued_qty' => (float) $r->issued],
                'order_lines' => [],
            ])->values()->all();
    }

    // 품목 외주 출고 : 보낼 자재의 재고 LOT ( 품목 하나 · 11-26 )
    public function itemLots(Request $request, \MesCore\Production\Services\MaterialIssueService $issues) {
        $v    = $request->validate(['item_idx' => 'required|integer']);
        $item = \MesCore\Config\Models\Item::find($v['item_idx']);
        if (!$item) return response()->json(['message' => 'NotFound'], 404);
        return response()->json([
            'item' => ['item_idx' => (int) $item->item_idx, 'item_code' => $item->item_code, 'item_name' => $item->item_name, 'item_spec' => $item->spec, 'spec_unit' => $item->spec_unit],
            'lots' => ($issues->lotCandidates(collect([$item->item_idx]))[$item->item_idx] ?? collect())->values(),
        ]);
    }

    // 품목 외주 출고 : 바코드( LOT 번호 ) → 그 LOT 의 품목 · 재고 ( 11-26 )
    public function lotScan(Request $request, \MesCore\Production\Services\MaterialIssueService $issues) {
        $v = $request->validate(['code' => 'required|string|max:100'], [], ['code' => '바코드']);
        $code = trim($v['code']);
        $r = app(\MesCore\Label\Services\LabelService::class)->lookup($code);
        if ($r['status'] === 'SCRAPPED') {
            throw \Illuminate\Validation\ValidationException::withMessages(['code' => ["{$code} : 폐기된 라벨입니다."]]);
        }
        $lot = ($r['status'] === 'OK' && !empty($r['lot_idx'])) ? \MesCore\Stock\Models\Lot::find($r['lot_idx']) : null;
        if (!$lot) {
            throw \Illuminate\Validation\ValidationException::withMessages(['code' => ["{$code} : LOT 를 찾을 수 없는 번호입니다."]]);
        }
        $lots = collect($issues->lotCandidates(collect([$lot->item_idx]))[$lot->item_idx] ?? [])->where('lot_idx', (int) $lot->lot_idx)->values();
        if ($lots->isEmpty()) {
            throw \Illuminate\Validation\ValidationException::withMessages(['code' => ["{$lot->lot_no} : 보낼 수 있는 재고가 없습니다."]]);
        }
        $item = \MesCore\Config\Models\Item::find($lot->item_idx);
        return response()->json([
            'item' => ['item_idx' => (int) $item->item_idx, 'item_code' => $item->item_code, 'item_name' => $item->item_name, 'item_spec' => $item->spec, 'spec_unit' => $item->spec_unit],
            'lots' => $lots,
        ]);
    }

    public function issue(Request $request) {
        $d = $request->validate([
            'work_order_op_idx' => 'nullable|integer',   // 비면 품목 외주 ( 발주 줄 필수 · 11-26 )
            'partner_idx'       => 'required|integer',
            'qty'               => 'required|numeric|gt:0|max:999999999999',
            'amount'            => 'nullable|numeric|min:0|max:9999999999999',
            'issued_at'         => 'required|date_format:Y-m-d\TH:i',
            'remark'            => 'nullable|string|max:200',
            'subcon_order_line_idx' => 'nullable|integer',   // 외주 발주서에서 출고 ( 11-23 — 금액은 발주 단가로 )
            // 내보낼 LOT ( 공정 LOT 추적 지시 ) : [ input_type MATERIAL · RUN, lot_idx, qty ]
            'inputs'              => 'nullable|array|max:100',
            'inputs.*.input_type' => 'required|in:MATERIAL,RUN',
            'inputs.*.lot_idx'    => 'required|integer',
            'inputs.*.qty'        => 'nullable|numeric|min:0|max:999999999999',   // 앞 공정 실적 LOT 만 ( 자재 LOT 는 수량 없음 · 11-12 — 0 보다 큰지는 서비스가 )
            // 품목 외주 ( 11-26 ) : 보낼 자재 = 재고 줄 · 수량 ( 바로 차감 )
            'materials'                     => 'nullable|array|max:100',
            'materials.*.stock_balance_idx' => 'required|integer',
            'materials.*.qty'               => 'required|numeric|gt:0|max:999999999999',
        ], ['qty.gt' => '수량은 0보다 커야 합니다.', 'inputs.*.qty.gt' => 'LOT 수량은 0보다 커야 합니다.', 'materials.*.qty.gt' => '자재 수량은 0보다 커야 합니다.'], ['partner_idx' => '외주처', 'qty' => '수량', 'amount' => '외주 금액', 'issued_at' => '출고 일시', 'inputs.*.qty' => 'LOT 수량']);
        $issue = $this->subcon->issue($d);
        return response()->json(['message' => 'Success', 'issue_no' => $issue->issue_no, 'subcon_issue_idx' => (int) $issue->subcon_issue_idx, 'warnings' => $issue->warnings ?? []]);
    }

    // 외주 출고 때 고를 LOT ( 공정 LOT 추적 — 공정실적과 같은 후보 · 외주 출고 권한으로 )
    public function inputCandidates(Request $request, OpResultService $results) {
        $v  = $request->validate(['work_order_op_idx' => 'required|integer']);
        $op = WorkOrderOp::find($v['work_order_op_idx']);
        if (!$op) {
            return response()->json(['message' => 'NotFound'], 404);
        }
        // 이미 외주로 내보낸 수량 ( 12-14 ) — 입고 전이면 실적 연결( linked_qty )이 없어 다 남은 것처럼 보였다
        //   sent_qty = 외주 출고 합 · linked_qty = 둘 중 큰 쪽( 기본 수량 = 남은 수량 ) · blocked = 다 내보냄( 고를 수 없음 )
        $cand = $results->inputCandidates($op);
        $sent = $this->subcon->sentLots($op->work_order_op_idx);
        $cand['runs'] = array_map(function ($r) use ($sent) {
            $s = (float) ($sent[$r['lot_idx']] ?? 0);
            return array_merge($r, [
                'sent_qty'   => $s,
                'blocked'    => $s > 0 && $s >= (float) $r['qty'] - 0.000001,
                'linked_qty' => max((float) $r['linked_qty'], $s),
            ]);
        }, $cand['runs']);
        return response()->json($cand);
    }

    // 출고 일시만 수정 ( 11-25 · DateEdit ) — 재공 이력( 앞 공정 − )도 함께
    public function editIssueDate(Request $request) {
        $d        = $request->validate(['subcon_issue_idx' => 'required|integer']);
        $warnings = $this->subcon->editIssueDate((int) $d['subcon_issue_idx'], DateEdit::dateTime($request->input('issued_at'), 'issued_at', '출고 일시'));
        return response()->json(['message' => '출고 일시를 고쳤습니다.', 'warnings' => $warnings]);
    }

    public function cancelIssue(Request $request) {
        $d = $request->validate(['subcon_issue_idx' => 'required|integer']);
        $this->subcon->cancelIssue((int) $d['subcon_issue_idx']);
        return response()->json(['message' => 'Success']);
    }

    // 출고 목록 ( 출고 화면 · 입고 화면 공용 ) — open=1 이면 입고할 수량이 남은 것만
    public function issues(Request $request) {
        $v = $request->validate([
            'from' => 'nullable|date_format:Y-m-d', 'to' => 'nullable|date_format:Y-m-d',
            'keyword' => 'nullable|string|max:100', 'search_field' => 'nullable|string|max:30',
            'partner_idx' => 'nullable|integer', 'open' => 'nullable|boolean', 'include_canceled' => 'nullable|boolean',
        ]);
        $q = $this->issueBase()
            ->leftJoinSub(DB::table('subcon_receipt')->where('status', '!=', 'CANCELED')->groupBy('subcon_issue_idx')
                ->selectRaw('subcon_issue_idx, SUM(qty) as received, SUM(COALESCE(pass_qty,0)) as passed, SUM(COALESCE(fail_qty,0)) as failed, SUM(status = "WAIT") as waiting'), 'rc', 'rc.subcon_issue_idx', '=', 's.subcon_issue_idx')
            ->addSelect(DB::raw('COALESCE(rc.received,0) as received'), DB::raw('COALESCE(rc.passed,0) as passed'), DB::raw('COALESCE(rc.failed,0) as failed'), DB::raw('COALESCE(rc.waiting,0) as waiting'))
                // 재공 이력( 앞 공정 − )이 있는 출고 — 날짜 수정 때 경고 ( 11-25 )
                ->addSelect(DB::raw("EXISTS ( SELECT 1 FROM wip_txn w WHERE w.subcon_issue_idx = s.subcon_issue_idx AND w.is_reversal = 'N' ) as has_wip"));
        if (!filter_var($v['include_canceled'] ?? false, FILTER_VALIDATE_BOOLEAN)) $q->where('s.is_canceled', 'N');
        if (filter_var($v['open'] ?? false, FILTER_VALIDATE_BOOLEAN)) $q->where('s.is_canceled', 'N')->whereRaw('s.qty - COALESCE(rc.received,0) > 0.000001');
        $this->period($q, 's.issued_at', $v);
        if (!empty($v['partner_idx'])) $q->where('s.partner_idx', $v['partner_idx']);
        $this->keyword($q, $v);

        // 마지막 공정( 제품 입고 — 입고 때 창고 필요 ) — 그 페이지 지시만 한 번에
        $q->orderBy('s.issued_at')->orderBy('s.subcon_issue_idx');
        $this->tie = 's.subcon_issue_idx';
        //   $lastOps 는 준비 콜백이 나중에 채운다 → 행 함수는 참조로 받아야 한다
        //   ( 11-10 고침 : 화살표 함수 fn 은 만들 때의 빈 배열을 복사해 is_last 가 늘 false → 입고 창에 창고 칸이 안 보이고 서버는 창고 없음으로 거절 )
        $lastOps = [];
        $sentLots = [];   // 내보낸 LOT ( 공정 LOT 추적 · 그 페이지 출고만 )
        return $this->listResponse($request, $q, self::ISSUE_SORTABLE, 'rows', function ($r) use (&$lastOps, &$sentLots) {
            return $this->issueRow($r) + [
                'sent_lots'    => collect($sentLots[$r->subcon_issue_idx] ?? [])->map(fn ($l) => $l['lot_no'] . ' ' . rtrim(rtrim(number_format($l['qty'], 6, '.', ''), '0'), '.'))->implode(', '),
                'received_qty' => (float) $r->received,
                'passed_qty'   => (float) $r->passed,
                'failed_qty'   => (float) $r->failed,
                'waiting'      => (int) $r->waiting,
                'left_qty'     => $r->is_canceled === 'Y' ? 0.0 : max(0, (float) $r->qty - (float) $r->received),
                'is_last'      => $r->work_order_op_idx && ($lastOps[$r->work_order_idx] ?? null) === (int) $r->work_order_op_idx,
                'has_wip'      => (bool) $r->has_wip,
            ];
        }, function ($rows) use (&$lastOps, &$sentLots) {
            $lastOps  = $this->lastOps($rows->pluck('work_order_idx')->filter()->unique()->values()->all());
            $sentLots = $this->subcon->issueLots($rows->pluck('subcon_issue_idx')->all());
        });
    }

    // ---- 외주 입고 ----

    public function receive(Request $request) {
        $d = $request->validate([
            'subcon_issue_idx' => 'required|integer',
            'qty'              => 'required|numeric|gt:0|max:999999999999',
            'received_at'      => 'required|date_format:Y-m-d\TH:i',
            'warehouse_idx'    => 'nullable|integer',
            'remark'           => 'nullable|string|max:200',
        ], ['qty.gt' => '수량은 0보다 커야 합니다.'], ['qty' => '입고 수량', 'received_at' => '입고 일시', 'warehouse_idx' => '창고']);
        $rc = $this->subcon->receive($d);
        return response()->json(['message' => 'Success', 'receipt_no' => $rc->receipt_no, 'status' => $rc->status]);
    }

    // 입고 일시만 수정 ( 11-25 · DateEdit ) — 검사 없이 완료된 입고면 외주 공정 실적 · 재공 이력 · 제품 입고 원장도 함께
    public function editReceiptDate(Request $request) {
        $d        = $request->validate(['subcon_receipt_idx' => 'required|integer']);
        $warnings = $this->subcon->editReceiptDate((int) $d['subcon_receipt_idx'], DateEdit::dateTime($request->input('received_at'), 'received_at', '입고 일시'));
        return response()->json(['message' => '입고 일시를 고쳤습니다.', 'warnings' => $warnings]);
    }

    public function cancelReceipt(Request $request) {
        $d = $request->validate(['subcon_receipt_idx' => 'required|integer']);
        $this->subcon->cancelReceipt((int) $d['subcon_receipt_idx']);
        return response()->json(['message' => 'Success']);
    }

    // 입고 목록 ( 입고 화면 · 품질검사 화면 공용 ) — status 거르기
    public function receipts(Request $request) {
        $v = $request->validate([
            'from' => 'nullable|date_format:Y-m-d', 'to' => 'nullable|date_format:Y-m-d',
            'keyword' => 'nullable|string|max:100', 'search_field' => 'nullable|string|max:30',
            'partner_idx' => 'nullable|integer', 'status' => ['nullable', Rule::in(array_keys(SubconService::RECEIPT_STATUSES))],
            'hide_canceled' => 'nullable|boolean',   // 상태를 고르지 않았을 때 취소분 빼기 ( 품질검사 화면 — 페이징이라 서버에서 거른다 )
        ]);
        $q = $this->issueBase()->join('subcon_receipt as r', 'r.subcon_issue_idx', '=', 's.subcon_issue_idx')
            ->leftJoin('account_member as iu', 'iu.account_idx', '=', 'r.create_account_idx')
            ->leftJoin('inspection as insp', 'insp.inspection_idx', '=', 'r.inspection_idx')
            ->leftJoin('account_member as qu', 'qu.account_idx', '=', 'insp.inspector_idx')
            ->leftJoin('work_order_op_run as rr', 'rr.run_idx', '=', 'r.run_idx')   // 입고로 생긴 실적 ( 제품 입고 여부 — 날짜 수정 경고 · 11-25 )
            ->leftJoin('lot as rl', 'rl.lot_idx', '=', 'r.lot_idx')   // 품목 외주 입고 LOT ( 11-26 )
            ->addSelect('r.inspection_idx', 'r.run_idx', 'rr.stock_txn_line_idx as run_line_idx', 'r.subcon_receipt_idx', 'r.receipt_no', 'r.qty as r_qty', 'r.pass_qty', 'r.fail_qty', 'r.status as r_status', 'r.received_at', 'r.done_at', 'r.remark as r_remark',
                DB::raw("COALESCE(NULLIF(qu.user_name, ''), qu.user_id) as inspector_name"), 'r.stock_txn_idx as r_txn_idx',
                DB::raw(\MesCore\Stock\Models\Lot::showSql('rl') . ' as receipt_lot_no'));
        if (!empty($v['status'])) $q->where('r.status', $v['status']);
        elseif (filter_var($v['hide_canceled'] ?? false, FILTER_VALIDATE_BOOLEAN)) $q->where('r.status', '!=', 'CANCELED');
        $this->period($q, 'r.received_at', $v);
        if (!empty($v['partner_idx'])) $q->where('s.partner_idx', $v['partner_idx']);
        $this->keyword($q, $v);

        $q->orderBy('r.received_at')->orderBy('r.subcon_receipt_idx');
        $this->tie = 'r.subcon_receipt_idx';
        return $this->listResponse($request, $q, self::RECEIPT_SORTABLE, 'rows', fn ($r) => $this->issueRow($r) + [
            'subcon_receipt_idx' => $r->subcon_receipt_idx,
            'receipt_no'         => $r->receipt_no,
            'receipt_qty'        => (float) $r->r_qty,
            'pass_qty'           => $r->pass_qty !== null ? (float) $r->pass_qty : null,
            'fail_qty'           => $r->fail_qty !== null ? (float) $r->fail_qty : null,
            'status'             => $r->r_status,
            'status_label'       => SubconService::RECEIPT_STATUSES[$r->r_status] ?? $r->r_status,
            'received_at'        => substr((string) $r->received_at, 0, 16),
            'done_at'            => substr((string) $r->done_at, 0, 16),
            'receipt_remark'     => $r->r_remark,
            'inspector_name'     => $r->inspector_name,
            // 날짜 수정 ( 11-25 ) : 검사 없이 완료 = 입고 일시가 실적 시각 → 실적 · 재공 이력( · 제품 입고 원장 )도 함께
            'inspected'          => (bool) $r->inspection_idx,
            'has_run'            => (bool) $r->run_idx,
            'run_received'       => (bool) $r->run_line_idx || (bool) $r->r_txn_idx,   // 품목 외주 입고도 재고 원장이 바뀐다
            'receipt_lot_no'     => $r->receipt_lot_no,
        ]);
    }

    // ---- 외주 품질검사 ----

    public function inspect(Request $request, int $receiptIdx) {
        $d = $request->validate([
            'pass_qty'         => 'required|numeric|min:0|max:999999999999',
            'fail_qty'         => 'nullable|numeric|min:0|max:999999999999',
            'defect_type_code' => 'nullable|string|max:30',
            'reason'           => 'nullable|string|max:200',
            'defects'                    => 'nullable|array|max:20',   // 불량 여러 줄 ( 11-12 )
            'defects.*.defect_type_code' => 'nullable|string|max:30',
            'defects.*.qty'              => 'nullable|numeric|min:0|max:999999999999',
            'defects.*.reason'           => 'nullable|string|max:200',
            'inspector_idx'    => ['required', 'integer', User::pickableRule()],
            'inspected_at'     => 'required|date_format:Y-m-d\TH:i',
            ...\MesCore\Quality\Services\InspectionTime::rules(),   // 검사 시작 · 종료 ( 12-17 )
            'remark'           => 'nullable|string|max:2000',
        ], \MesCore\Quality\Services\InspectionTime::messages(), \MesCore\Quality\Services\InspectionTime::LABELS + ['pass_qty' => '합격', 'fail_qty' => '불합격', 'defect_type_code' => '불량 유형', 'reason' => '불량 상세', 'inspector_idx' => '검사자', 'inspected_at' => '검사일시']);
        $this->subcon->inspect($receiptIdx, $d);
        return response()->json(['message' => 'Success']);
    }

    // 검사일시만 수정 ( 11-25 · DateEdit ) — 완료 · 실적 시각( 제품 입고 원장 )도 함께
    public function editInspectionDate(int $receiptIdx, Request $request, \MesCore\Quality\Services\InspectionDateService $dates) {
        $warnings = $this->subcon->editInspectionDate($receiptIdx, $dates->read($request->input('inspected_at')), $dates);
        return response()->json(['message' => '검사일시를 고쳤습니다.', 'warnings' => $warnings]);
    }

    // 검사 결과 한 건 ( 검사 창 )
    public function inspection(int $receiptIdx, DefectService $defects) {
        $rc = DB::table('subcon_receipt')->where('subcon_receipt_idx', $receiptIdx)->first();
        $insp = $rc?->inspection_idx ? \MesCore\Quality\Models\Inspection::with(['defects', 'inspector'])->find($rc->inspection_idx) : null;
        return response()->json(['inspection' => $insp ? [
            'inspection_idx' => $insp->inspection_idx,
            'result'         => $insp->result,
            'pass_qty'       => (float) $insp->pass_qty,
            'fail_qty'       => (float) $insp->fail_qty,
            'inspected_at'   => $insp->inspected_at?->format('Y-m-d H:i'),
            ...\MesCore\Quality\Services\InspectionTime::out($insp),
            'inspector_name' => $insp->inspector?->user_name ?: $insp->inspector?->user_id,
            ...$defects->summary($insp->defects),   // defect_type · reason ( 불량 여러 줄 요약 )
            'remark'         => $insp->remark,
            'is_canceled'    => $insp->is_canceled === 'Y',
            // 검사일시 수정 ( 11-25 ) : 합격분 실적( 재공 이력 )이 있으면 그 시각도 · 제품 입고까지 했으면 원장 일시도 바뀐다 → 확인 창
            'has_run'        => $rc->run_idx && DB::table('work_order_op_run')->where('run_idx', $rc->run_idx)->where('is_canceled', 'N')->exists(),
            'run_received'   => $rc->run_idx && DB::table('work_order_op_run')->where('run_idx', $rc->run_idx)->where('is_canceled', 'N')->whereNotNull('stock_txn_line_idx')->exists(),
        ] : null]);
    }

    // ---- 외주 이력 : 출고 − · 입고 + ( 합격분 · 불합격은 칸으로 ) ----

    public function history(Request $request) {
        $v = $request->validate([
            'from' => 'nullable|date_format:Y-m-d', 'to' => 'nullable|date_format:Y-m-d',
            'keyword' => 'nullable|string|max:100', 'search_field' => 'nullable|string|max:30',
            'partner_idx' => 'nullable|integer',
        ]);
        // 외주 출고 ( 12-03 ) : 공정 외주 = 그 품목 −출고 수량 / 품목 외주 = 보낸 자재 LOT 줄마다 그 자재 −수량 ( 받을 품목은 출고되지 않는다 — 전에는 받을 품목이 − 로 보였다 )
        //   품목 외주인데 보낸 자재가 없으면 받을 품목 줄 · 수량 0
        $out = $this->issueBase()->where('s.is_canceled', 'N')
            ->where(fn ($w) => $w->whereNotNull('s.work_order_op_idx')->orWhereNull('s.stock_txn_idx'))
            ->addSelect(DB::raw("'ISSUE' as kind"), 's.issued_at as at', DB::raw('CASE WHEN s.work_order_op_idx IS NULL THEN 0 ELSE -s.qty END as move_qty'), DB::raw('NULL as fail'), 's.issue_no as doc_no');
        $outMat = $this->issueBase(true)->where('s.is_canceled', 'N')->whereNull('s.work_order_op_idx')
            ->addSelect(DB::raw("'ISSUE' as kind"), 's.issued_at as at', DB::raw('-ml.qty as move_qty'), DB::raw('NULL as fail'), 's.issue_no as doc_no');
        $in = $this->issueBase()->join('subcon_receipt as r', 'r.subcon_issue_idx', '=', 's.subcon_issue_idx')->where('r.status', 'DONE')
            ->addSelect(DB::raw("'RECEIPT' as kind"), 'r.done_at as at', DB::raw('r.pass_qty as move_qty'), DB::raw('r.fail_qty as fail'), 'r.receipt_no as doc_no');
        foreach ([$out, $outMat, $in] as $q) {
            if (!empty($v['partner_idx'])) $q->where('s.partner_idx', $v['partner_idx']);
            $this->keyword($q, $v);
        }
        $this->period($out, 's.issued_at', $v);
        $this->period($outMat, 's.issued_at', $v);
        $this->period($in, 'r.done_at', $v);

        // 출고 · 입고를 한 쿼리로 합쳐( UNION ALL ) 서버에서 정렬 · 페이징 ( 전에는 둘 다 전부 읽어 PHP 에서 합쳤다 )
        $q = DB::query()->fromSub($out->unionAll($outMat)->unionAll($in), 'h')->select('h.*')->orderBy('h.at', 'desc')->orderByRaw("h.kind = 'RECEIPT'")->orderBy('h.doc_no');
        $this->tie = 'h.doc_no';
        return $this->listResponse($request, $q, self::HISTORY_SORTABLE, 'rows', fn ($r) => $this->issueRow($r) + [
            'kind'       => $r->kind,
            'kind_label' => $r->kind === 'ISSUE' ? '외주 출고' : '외주 입고',
            'at'         => substr((string) $r->at, 0, 16),
            'move_qty'   => (float) $r->move_qty,
            'fail_qty'   => $r->fail !== null ? (float) $r->fail : null,
            'doc_no'     => $r->doc_no,
        ]);
    }

    // ---- 내부 ----

    // 출고 + 지시 · 공정 · 품목 · 외주처
    //   materials ( 12-03 · 외주 이력 ) : 품목 외주의 보낸 자재 줄( 출고 전표 줄 ml )마다 · 품목 = 그 자재 · 외주 금액은 첫 줄에만
    private function issueBase(bool $materials = false): Builder {
        $q = DB::table('subcon_issue as s')
            ->leftJoin('work_order as wo', 'wo.work_order_idx', '=', 's.work_order_idx')   // 품목 외주면 없음 ( 11-26 )
            ->leftJoin('work_order_op as op', 'op.work_order_op_idx', '=', 's.work_order_op_idx')
            ->leftJoin('process as p', 'p.process_idx', '=', 'op.process_idx');
        if ($materials) {
            $q->join('stock_txn_line as ml', 'ml.stock_txn_idx', '=', 's.stock_txn_idx')->where('ml.line_status', '!=', 'CANCELED');
        }
        return $q
            ->join('item as i', 'i.item_idx', '=', DB::raw($materials ? 'ml.item_idx' : 'COALESCE(s.item_idx, wo.item_idx)'))
            ->join('partner as pt', 'pt.partner_idx', '=', 's.partner_idx')
            ->leftJoin('account_member as su', 'su.account_idx', '=', 's.create_account_idx')
            ->select('s.subcon_issue_idx', 's.issue_no', 's.work_order_idx', 's.work_order_op_idx', 's.partner_idx', 's.qty',
                $materials ? DB::raw('CASE WHEN ml.stock_txn_line_idx = (SELECT MIN(x.stock_txn_line_idx) FROM stock_txn_line x WHERE x.stock_txn_idx = s.stock_txn_idx) THEN s.amount ELSE 0 END as amount') : 's.amount',
                's.issued_at', 's.remark', 's.is_canceled',
                'wo.wo_no', 'i.item_code', 'i.item_name', 'i.spec as item_spec', 'i.spec_unit', DB::raw('COALESCE(p.process_name, s.work_name) as process_name'), 'pt.partner_name',
                's.item_idx as s_item_idx', 's.stock_txn_idx as s_txn_idx',
                DB::raw("COALESCE(NULLIF(su.user_name, ''), su.user_id) as issuer_name"));
    }

    private function issueRow(object $r): array {
        return [
            'subcon_issue_idx'  => $r->subcon_issue_idx,
            'kind'              => $r->work_order_op_idx ? 'OP' : 'ITEM',   // ITEM = 품목 외주 ( 11-26 · 입고 때 창고 필수 )
            'has_stock_txn'     => (bool) $r->s_txn_idx,
            'issue_no'          => $r->issue_no,
            'work_order_idx'    => $r->work_order_idx,
            'work_order_op_idx' => $r->work_order_op_idx,
            'wo_no'             => $r->wo_no,
            'item_code'         => $r->item_code,
            'item_name'         => $r->item_name,
            'item_spec'         => $r->item_spec,
            'spec_unit'         => $r->spec_unit,
            'process_name'      => $r->process_name,
            'partner_idx'       => $r->partner_idx,
            'partner_name'      => $r->partner_name,
            'qty'               => (float) $r->qty,
            'amount'            => (float) $r->amount,
            'issued_at'         => substr((string) $r->issued_at, 0, 16),
            'remark'            => $r->remark,
            'is_canceled'       => $r->is_canceled === 'Y',
            'issuer_name'       => $r->issuer_name,
        ];
    }

    private function keyword($q, array $v): void {
        $this->applyKeyword($q, $v['keyword'] ?? null, [
            'wo_no'     => fn ($q, $kw) => $q->where('wo.wo_no', 'like', $kw),
            'item_code' => fn ($q, $kw) => $q->where('i.item_code', 'like', $kw),
            'item_name' => fn ($q, $kw) => $q->where('i.item_name', 'like', $kw),
        ]);
    }

    private function period($q, string $col, array $v): void {
        if (!empty($v['from'])) $q->where($col, '>=', $v['from']);
        if (!empty($v['to']))   $q->where($col, '<', date('Y-m-d', strtotime($v['to'] . ' +1 day')));
    }

    /** @return array<int,int> 지시 → 마지막 공정( 수량 공정이면 ) */
    private function lastOps(array $woIdxs): array {
        if (!$woIdxs) return [];
        return WorkOrderOp::with('process')->whereIn('work_order_idx', $woIdxs)->orderBy('seq')->get()->groupBy('work_order_idx')
            ->map(fn ($ops) => $ops->last()?->isQtyOp() ? (int) $ops->last()->work_order_op_idx : 0)->all();
    }
}
