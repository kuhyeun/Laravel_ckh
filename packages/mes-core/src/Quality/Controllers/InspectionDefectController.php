<?php

namespace MesCore\Quality\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use MesCore\Basic\Models\SystemCode;
use MesCore\Http\Controller;
use MesCore\Http\Concerns\RespondsWithList;
use MesCore\Http\Concerns\SearchesKeyword;
use MesCore\Menu\Services\MenuPermissionService;
use MesCore\Quality\Services\DefectQuery;
use MesCore\Quality\Services\DefectService;
use MesCore\Quality\Services\InspectionTime;
use MesCore\Stock\Models\Lot;

// 검사불량이력 ( 12-01 · 품질관리 6005 · 6006 · 6007 · 6008 — 모두 Quality/InspectionDefect · 조회만 )
//   한 화면을 메뉴 넷이 같이 쓴다 — 메뉴의 page_options.insp_type : ALL( 탭 전체 · 수입 · 공정 · 출하 ) / INCOMING / PROCESS / SHIPPING
//   공정 = 공정검사 + 외주 품질검사( SUBCON — 지시 공정에 붙는 불량 )
//   볼 수 있는 검사 = 그 사람이 읽을 수 있는 메뉴들의 insp_type 합 ( ALL 메뉴가 있으면 전부 ) — 화면이 보낸 탭이 그 밖이면 403
class InspectionDefectController extends Controller {
    use SearchesKeyword, RespondsWithList;

    public const PAGE = 'Quality/InspectionDefect';
    private const TABS = ['INCOMING' => ['INCOMING'], 'PROCESS' => ['PROCESS', 'SUBCON'], 'SHIPPING' => ['SHIPPING']];
    private const STAGES = ['IFL_FIRST', 'IFL_MIDDLE', 'IFL_LAST'];   // 초 · 중 · 종 — 검사 기록의 종류 ( 불량은 PROCESS 로 남는다 )

    public function __construct(private MenuPermissionService $perms) {}

    public function formData() {
        return response()->json([
            'tabs'         => $this->allowedTabs(),
            'defect_types' => SystemCode::where('system_code_group_key', DefectService::TYPE_GROUP)->where('is_use', 'Y')->orderBy('sort_order')
                ->get(['system_code_key as value', 'system_code_name as label']),
        ]);
    }

    public function list(Request $request) {
        $q = $this->filtered($request)->orderByDesc('d.occurred_at')->orderByDesc('d.defect_idx');
        return $this->listResponse($request, $q, [
            'occurred_at' => 'd.occurred_at', 'item_code' => 'it.item_code', 'qty' => 'd.qty', 'defect_type' => 'd.defect_type_code',
        ], 'rows', fn ($r) => DefectQuery::row($r));
    }

    // 요약 : 건수 · 불량 수량 합 ( 단위별 ) · 많은 유형 상위 3
    public function summary(Request $request) {
        $base = $this->filtered($request);
        $byUnit = (clone $base)->reorder()->select(DB::raw('it.spec_unit AS unit, COUNT(*) AS cnt, SUM(d.qty) AS qty'))->groupBy('it.spec_unit')->get();   // select 로 조회 칸을 갈아 끼운다
        $top = (clone $base)->reorder()->groupBy('d.defect_type_code', 'c.system_code_name')
            ->select(DB::raw('d.defect_type_code AS code, c.system_code_name AS name, COUNT(*) AS cnt, SUM(d.qty) AS qty'))
            ->orderByDesc('cnt')->limit(3)->get();
        return response()->json([
            'count'  => (int) $byUnit->sum('cnt'),
            'qty'    => $byUnit->map(fn ($u) => ['unit' => $u->unit, 'qty' => (float) $u->qty])->values(),
            'top'    => $top->map(fn ($t) => ['name' => $t->name ?? $t->code ?? '( 없음 )', 'count' => (int) $t->cnt, 'qty' => (float) $t->qty])->values(),
        ]);
    }

    /**
     * 검사자별 합계 ( 12-17 ) — 누가 · 몇 건 · 얼마나 · 얼마 동안 검사했나
     *   불량이 없는 검사까지 모두 센다( 검사 기록 기준 · 취소 제외 ) · 기간 = 검사일시 · 불량 유형 조건은 걸지 않는다
     *   검사 시간 = 시작 ~ 종료 · 한 사람의 겹친 시간은 한 번만( InspectionTime::workedMinutes ) · 시간을 넣지 않은 검사는 no_time 으로 센다
     *   초 · 중 · 종은 판정만 하는 검사라 건수 · 시간 · 불량에는 들어가고 검사 수량 · 불량률에는 빠진다
     */
    public function inspectors(Request $request) {
        $v = $this->validated($request);
        $types = $this->typesOf($v['tab']);
        if (in_array('PROCESS', $types, true)) $types = array_merge($types, self::STAGES);

        $q = DB::table('inspection as i')
            ->leftJoin('account_member as u', 'u.account_idx', '=', 'i.inspector_idx')
            ->leftJoin('stock_txn_line as tl', fn ($j) => $j->on('tl.stock_txn_line_idx', '=', 'i.ref_idx')->where('i.ref_type', 'stock_txn_line'))
            ->leftJoin('stock_txn as t', 't.stock_txn_idx', '=', 'tl.stock_txn_idx')
            ->leftJoin('work_order_op as o', fn ($j) => $j->on('o.work_order_op_idx', '=', 'i.ref_idx')->where('i.ref_type', 'work_order_op'))
            ->leftJoin('subcon_receipt as rc', fn ($j) => $j->on('rc.subcon_receipt_idx', '=', 'i.ref_idx')->where('i.ref_type', 'subcon_receipt'))
            ->leftJoin('subcon_issue as si', 'si.subcon_issue_idx', '=', 'rc.subcon_issue_idx')
            ->leftJoin('work_order as w', 'w.work_order_idx', '=', DB::raw('COALESCE(o.work_order_idx, si.work_order_idx)'))
            ->leftJoin('shipment_line as sl', fn ($j) => $j->on('sl.shipment_line_idx', '=', 'i.ref_idx')->where('i.ref_type', 'shipment_line'))
            ->leftJoin('shipment as s', 's.shipment_idx', '=', 'sl.shipment_idx')
            ->leftJoin('item as it', 'it.item_idx', '=', DB::raw('COALESCE(tl.item_idx, w.item_idx, sl.item_idx, si.item_idx)'))
            ->leftJoin('lot as l', 'l.lot_idx', '=', DB::raw('COALESCE(tl.lot_idx, w.lot_idx)'))
            ->whereIn('i.insp_type', $types)->where('i.is_canceled', 'N');
        if (!empty($v['from'])) $q->where('i.inspected_at', '>=', $v['from'] . ' 00:00:00');
        if (!empty($v['to']))   $q->where('i.inspected_at', '<=', $v['to'] . ' 23:59:59');
        $this->applyKeyword($q, $v['keyword'] ?? null, [
            'item_code' => fn ($q, $kw) => $q->where('it.item_code', 'like', $kw),
            'item_name' => fn ($q, $kw) => $q->where('it.item_name', 'like', $kw),
            'lot_no'    => fn ($q, $kw) => $q->where(fn ($o) => Lot::whereNoLike($o, $kw, 'l')
                ->orWhereExists(fn ($x) => Lot::whereNoLike($x->from('inspection_lot as il')->join('lot as l1', 'l1.lot_idx', '=', 'il.lot_idx')->whereColumn('il.inspection_idx', 'i.inspection_idx'), $kw, 'l1'))
                ->orWhereExists(fn ($x) => Lot::whereNoLike($x->from('shipment_pick as sp')->join('lot as l2', 'l2.lot_idx', '=', 'sp.lot_idx')->whereColumn('sp.shipment_line_idx', 'sl.shipment_line_idx'), $kw, 'l2'))),
            'ref_no'    => fn ($q, $kw) => $q->where(fn ($o) => $o->where('t.txn_no', 'like', $kw)->orWhere('w.wo_no', 'like', $kw)->orWhere('s.shipment_no', 'like', $kw)),
            'reason'    => fn ($q, $kw) => $q->whereExists(fn ($x) => $x->from('defect as d')->whereColumn('d.inspection_idx', 'i.inspection_idx')->where('d.reason', 'like', $kw)),
        ]);

        $by = [];
        foreach ($q->select('i.inspector_idx', 'u.user_name', 'u.user_id', 'i.insp_type', 'i.pass_qty', 'i.fail_qty', 'i.started_at', 'i.ended_at', 'it.spec_unit')->get() as $r) {
            $k = (int) $r->inspector_idx;
            $p = $by[$k] ?? ['inspector_idx' => $k, 'inspector' => $r->user_name ?: ($r->user_id ?: '( 없음 )'), 'count' => 0, 'kinds' => [], 'units' => [], 'timed' => 0, 'no_time' => 0, 'spans' => []];
            $stage = in_array($r->insp_type, self::STAGES, true);
            $kind  = $stage ? 'STAGE' : $r->insp_type;
            $unit  = (string) $r->spec_unit;
            $p['count']++;
            $p['kinds'][$kind] = ($p['kinds'][$kind] ?? 0) + 1;
            $p['units'][$unit] ??= ['qty' => 0.0, 'fail' => 0.0, 'stage_fail' => 0.0];
            if ($stage) {
                $p['units'][$unit]['stage_fail'] += (float) $r->fail_qty;
            } else {
                $p['units'][$unit]['qty']  += (float) $r->pass_qty + (float) $r->fail_qty;
                $p['units'][$unit]['fail'] += (float) $r->fail_qty;
            }
            if ($r->started_at && $r->ended_at) {
                $p['timed']++;
                $p['spans'][] = [strtotime($r->started_at), strtotime($r->ended_at)];
            } else {
                $p['no_time']++;
            }
            $by[$k] = $p;
        }
        $rows = collect($by)->map(function ($p) {
            $p['minutes'] = InspectionTime::workedMinutes($p['spans']);
            $p['units']   = $this->unitRows($p['units']);
            unset($p['spans']);
            return $p;
        })->sort(fn ($a, $b) => [$b['minutes'], $b['count'], $a['inspector']] <=> [$a['minutes'], $a['count'], $b['inspector']])->values();

        return response()->json([
            'rows'  => $rows,
            'total' => [
                'people'  => $rows->count(),
                'count'   => $rows->sum('count'),
                'timed'   => $rows->sum('timed'),
                'no_time' => $rows->sum('no_time'),
                'minutes' => $rows->sum('minutes'),
            ],
        ]);
    }

    // 단위별 검사 · 불량 수량 ( 많은 단위 먼저 ) — 불량 수량은 초 · 중 · 종까지 · 불량률은 검사 수량이 있는 검사만
    private function unitRows(array $units): array {
        return collect($units)->map(fn ($u, $unit) => [
            'unit' => (string) $unit, 'qty' => round($u['qty'], 6), 'fail_qty' => round($u['fail'] + $u['stage_fail'], 6),
            'rate' => $u['qty'] > 0 ? round($u['fail'] / $u['qty'] * 100, 2) : null,
        ])->sortByDesc('qty')->values()->all();
    }

    // ---- ----

    private function validated(Request $request): array {
        $v = $request->validate([
            'tab'           => ['required', Rule::in(['ALL', 'INCOMING', 'PROCESS', 'SHIPPING'])],
            'from'          => 'nullable|date_format:Y-m-d',
            'to'            => 'nullable|date_format:Y-m-d|after_or_equal:from',
            'keyword'       => 'nullable|string|max:100',
            'defect_type'   => 'nullable|string|max:30',
            'with_canceled' => 'nullable|in:0,1',
        ], [], ['from' => '시작일', 'to' => '종료일']);

        $allowed = $this->allowedTabs();
        if (!in_array($v['tab'], $allowed, true)) abort(403);   // ALL 메뉴가 있으면 allowed 에 넷 다 들어 있다
        return $v;
    }

    private function typesOf(string $tab): array {
        return $tab === 'ALL' ? array_merge(...array_values(self::TABS)) : self::TABS[$tab];
    }

    private function filtered(Request $request) {
        $v = $this->validated($request);
        $q = DefectQuery::base()->whereIn('d.insp_type', $this->typesOf($v['tab']));
        if (!empty($v['from']))        $q->where('d.occurred_at', '>=', $v['from'] . ' 00:00:00');
        if (!empty($v['to']))          $q->where('d.occurred_at', '<=', $v['to'] . ' 23:59:59');
        if (!empty($v['defect_type'])) $q->where('d.defect_type_code', $v['defect_type']);
        if (($v['with_canceled'] ?? '0') !== '1') $q->where('d.is_canceled', 'N');
        $this->applyKeyword($q, $v['keyword'] ?? null, DefectQuery::keywordFields() + [
            'ref_no' => fn ($q, $kw) => $q->where(fn ($o) => $o->where('t.txn_no', 'like', $kw)->orWhere('w.wo_no', 'like', $kw)->orWhere('s.shipment_no', 'like', $kw)),
        ]);
        return $q;
    }

    /** 이 사람이 볼 수 있는 탭 — 읽을 수 있는 검사불량이력 메뉴들의 insp_type ( ALL 이 있으면 ALL + 셋 ) */
    private function allowedTabs(): array {
        $user = Auth::user();
        $out = [];
        foreach (DB::table('system_menu')->where('page_component', self::PAGE)->where('is_use', 'Y')->get(['menu_code', 'page_options']) as $m) {
            if (!$user || !$this->perms->can($user, (string) $m->menu_code, 'can_read')) continue;
            $t = json_decode((string) $m->page_options, true)['insp_type'] ?? 'ALL';
            $out = array_merge($out, $t === 'ALL' ? ['ALL', 'INCOMING', 'PROCESS', 'SHIPPING'] : [$t]);
        }
        return array_values(array_unique($out));
    }
}
