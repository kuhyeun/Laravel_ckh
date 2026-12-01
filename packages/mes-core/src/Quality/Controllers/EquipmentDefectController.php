<?php

namespace MesCore\Quality\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use MesCore\Basic\Models\SystemCode;
use MesCore\Http\Controller;
use MesCore\Quality\Services\DefectEquipment;
use MesCore\Quality\Services\DefectQuery;

// 설비별 불량분석 ( 12-01 · 품질관리 6009 — Quality/EquipmentDefect · 조회만 )
//   공정 불량( insp_type PROCESS — 외주 검사 제외 · 취소 제외 )을 불량 설비( defect.equipment_idx )로 묶는다 · 설비가 없으면 「설비 미지정」
//   생산 수량 = 같은 기간( 실적 일시 ) 그 설비의 공정 실적 수량 합 ( 취소 제외 ) · 불량률 = 불량 수량 ÷ 생산 수량
//   상세 : 그 설비의 불량 목록 · 유형별 ( 설비 근거 : 실적 · 선택 · 추정 )
class EquipmentDefectController extends Controller {

    public function formData() {
        return response()->json(['lines' => SystemCode::where('system_code_group_key', 'EQUIPMENT_LINE')->where('is_use', 'Y')->orderBy('sort_order')
            ->get(['system_code_key as value', 'system_code_name as label'])]);
    }

    public function summary(Request $request) {
        $v = $this->period($request);
        $defects = DB::table('defect as d')->where('d.insp_type', 'PROCESS')->where('d.is_canceled', 'N')
            ->where('d.occurred_at', '>=', $v['from'] . ' 00:00:00')->where('d.occurred_at', '<=', $v['to'] . ' 23:59:59')
            ->groupBy('d.equipment_idx')
            ->selectRaw('d.equipment_idx, COUNT(*) AS cnt, SUM(d.qty) AS qty, SUM(d.equipment_src = \'AUTO\') AS guessed')
            ->get()->keyBy(fn ($r) => (int) $r->equipment_idx);
        $prod = DB::table('work_order_op_run')->where('is_canceled', 'N')->whereNotNull('equipment_idx')
            ->where('worked_at', '>=', $v['from'] . ' 00:00:00')->where('worked_at', '<=', $v['to'] . ' 23:59:59')
            ->groupBy('equipment_idx')->selectRaw('equipment_idx, SUM(qty) AS qty')->pluck('qty', 'equipment_idx');
        // 유형 상위 ( 설비마다 가장 많은 유형 )
        $types = DB::table('defect as d')
            ->leftJoin('system_code as c', fn ($j) => $j->on('c.system_code_key', '=', 'd.defect_type_code')->where('c.system_code_group_key', \MesCore\Quality\Services\DefectService::TYPE_GROUP))
            ->where('d.insp_type', 'PROCESS')->where('d.is_canceled', 'N')
            ->where('d.occurred_at', '>=', $v['from'] . ' 00:00:00')->where('d.occurred_at', '<=', $v['to'] . ' 23:59:59')
            ->groupBy('d.equipment_idx', 'd.defect_type_code', 'c.system_code_name')
            ->selectRaw('d.equipment_idx, COALESCE(c.system_code_name, d.defect_type_code, \'( 없음 )\') AS name, SUM(d.qty) AS qty')
            ->get()->groupBy(fn ($r) => (int) $r->equipment_idx)->map(fn ($g) => $g->sortByDesc('qty')->first()->name);

        $ids = collect($defects->keys())->merge(collect($prod->keys())->map(fn ($x) => (int) $x))->filter()->unique()->values();
        $lines = SystemCode::where('system_code_group_key', 'EQUIPMENT_LINE')->pluck('system_code_name', 'system_code_key');
        $eqs = DB::table('equipment')->whereIn('equipment_idx', $ids->all() ?: [0])
            ->when($v['line_code'] ?? null, fn ($q, $l) => $q->where('line_code', $l))
            ->get(['equipment_idx', 'equipment_code', 'equipment_name', 'line_code', 'is_use'])->keyBy('equipment_idx');

        $rows = $eqs->map(function ($e) use ($defects, $prod, $types, $lines) {
            $d = $defects->get((int) $e->equipment_idx);
            $p = (float) ($prod[$e->equipment_idx] ?? 0);
            $q = (float) ($d->qty ?? 0);
            return [
                'equipment_idx' => (int) $e->equipment_idx, 'equipment_code' => $e->equipment_code, 'equipment_name' => $e->equipment_name,
                'line_name' => $e->line_code ? ($lines[$e->line_code] ?? $e->line_code) : null, 'is_use' => $e->is_use,
                'defect_count' => (int) ($d->cnt ?? 0), 'defect_qty' => $q, 'guessed' => (int) ($d->guessed ?? 0),
                'prod_qty' => $p, 'rate' => $p > 0 ? round($q / $p * 100, 2) : null,
                'top_type' => $types[(int) $e->equipment_idx] ?? null,
            ];
        })->values();
        if (($v['defect_only'] ?? '0') === '1') $rows = $rows->filter(fn ($r) => $r['defect_count'] > 0)->values();
        $rows = $rows->sortBy([fn ($a, $b) => ($b['rate'] ?? -1) <=> ($a['rate'] ?? -1), fn ($a, $b) => $b['defect_qty'] <=> $a['defect_qty']])->values();

        $none = $defects->get(0);
        return response()->json([
            'rows' => $rows,
            'unassigned' => $none && empty($v['line_code']) ? ['defect_count' => (int) $none->cnt, 'defect_qty' => (float) $none->qty, 'top_type' => $types[0] ?? null] : null,
            'total' => ['defect_count' => (int) $defects->sum('cnt'), 'defect_qty' => (float) $defects->sum('qty'), 'prod_qty' => (float) $prod->sum()],
        ]);
    }

    // 상세 : 그 설비( 0 = 미지정 )의 불량 목록 · 유형별
    public function detail(Request $request, int $equipmentIdx) {
        $v = $this->period($request);
        $q = DefectQuery::base()->where('d.insp_type', 'PROCESS')->where('d.is_canceled', 'N')
            ->where('d.occurred_at', '>=', $v['from'] . ' 00:00:00')->where('d.occurred_at', '<=', $v['to'] . ' 23:59:59')
            ->when($equipmentIdx > 0, fn ($q) => $q->where('d.equipment_idx', $equipmentIdx), fn ($q) => $q->whereNull('d.equipment_idx'))
            ->orderByDesc('d.occurred_at')->orderByDesc('d.defect_idx');
        $rows = $q->limit(1000)->get()->map(fn ($r) => DefectQuery::row($r));
        $types = $rows->groupBy('defect_type')->map(fn ($g, $k) => ['name' => $k, 'count' => $g->count(), 'qty' => (float) $g->sum('qty')])->sortByDesc('qty')->values();
        return response()->json(['rows' => $rows->values(), 'types' => $types, 'sources' => DefectEquipment::SOURCES]);
    }

    private function period(Request $request): array {
        $v = $request->validate([
            'from' => 'required|date_format:Y-m-d', 'to' => 'required|date_format:Y-m-d|after_or_equal:from',
            'line_code' => 'nullable|string|max:30', 'defect_only' => 'nullable|in:0,1',
        ], [], ['from' => '시작일', 'to' => '종료일']);
        return $v;
    }
}
