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

// 검사불량이력 ( 12-01 · 품질관리 6005 · 6006 · 6007 · 6008 — 모두 Quality/InspectionDefect · 조회만 )
//   한 화면을 메뉴 넷이 같이 쓴다 — 메뉴의 page_options.insp_type : ALL( 탭 전체 · 수입 · 공정 · 출하 ) / INCOMING / PROCESS / SHIPPING
//   공정 = 공정검사 + 외주 품질검사( SUBCON — 지시 공정에 붙는 불량 )
//   볼 수 있는 검사 = 그 사람이 읽을 수 있는 메뉴들의 insp_type 합 ( ALL 메뉴가 있으면 전부 ) — 화면이 보낸 탭이 그 밖이면 403
class InspectionDefectController extends Controller {
    use SearchesKeyword, RespondsWithList;

    public const PAGE = 'Quality/InspectionDefect';
    private const TABS = ['INCOMING' => ['INCOMING'], 'PROCESS' => ['PROCESS', 'SUBCON'], 'SHIPPING' => ['SHIPPING']];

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

    // ---- ----

    private function filtered(Request $request) {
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
        $types = $v['tab'] === 'ALL' ? array_merge(...array_values(self::TABS)) : self::TABS[$v['tab']];

        $q = DefectQuery::base()->whereIn('d.insp_type', $types);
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
