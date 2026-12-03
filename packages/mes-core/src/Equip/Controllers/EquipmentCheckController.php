<?php

namespace MesCore\Equip\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use MesCore\Basic\Models\SystemCode;
use MesCore\Equip\Models\EquipmentCheck;
use MesCore\Http\Controller;
use MesCore\Support\CheckSchedule;

// 설비보전관리 ( 12-01 · 설비관리 > 설비보전관리 9001 — Equip/EquipmentCheck )
//   설비 등록 · 점검 기준은 기준정보관리 > 설비관리 · 여기서는 점검 이력만 한 줄씩 쌓는다 ( 고치지 않음 — 지우고 다시 )
//   목록 : 설비 + 점검 기준 · 다음 점검일 · 미점검( 오늘보다 앞선 마지막 예정일 이후 이력이 없음 ) · 이력 건수 · 마지막 점검
class EquipmentCheckController extends Controller {
    use \MesCore\Http\Concerns\SearchesKeyword;

    public function formData() {
        return response()->json(['types' => EquipmentCheck::TYPES, 'results' => EquipmentCheck::RESULTS]);
    }

    public function list(Request $request) {
        $v = $request->validate([
            'keyword'     => 'nullable|string|max:100',
            'is_use'      => 'nullable|in:Y,N',
            'missed_only' => 'nullable|in:0,1',
        ]);
        $lines = SystemCode::where('system_code_group_key', 'EQUIPMENT_LINE')->pluck('system_code_name', 'system_code_key');
        $rows = $this->baseQuery()
            ->tap(fn ($q) => $this->applyKeyword($q, $v['keyword'] ?? null, [
                'equipment_code' => fn ($q, $kw) => $q->where('e.equipment_code', 'like', $kw),
                'equipment_name' => fn ($q, $kw) => $q->where('e.equipment_name', 'like', $kw),
            ]))
            ->when($v['is_use'] ?? null, fn ($q, $u) => $q->where('e.is_use', $u))
            ->orderBy('e.equipment_code')
            ->get()
            ->map(fn ($r) => $this->toRow($r, $lines));
        if (($v['missed_only'] ?? '0') === '1') {
            $rows = $rows->filter(fn ($r) => $r['overdue'])->values();
        }
        return response()->json(['rows' => $rows]);
    }

    public function show(int $equipmentIdx) {
        $r = $this->baseQuery()->where('e.equipment_idx', $equipmentIdx)->first() ?? abort(404, '설비를 찾을 수 없습니다.');
        $lines = SystemCode::where('system_code_group_key', 'EQUIPMENT_LINE')->pluck('system_code_name', 'system_code_key');
        return response()->json(['equipment' => $this->toRow($r, $lines), 'checks' => $this->checksOf($equipmentIdx)]);
    }

    public function checkAdd(Request $request) {
        $v = $request->validate([
            'equipment_idx' => 'required|integer|exists:equipment,equipment_idx',
            'check_date'    => 'required|date_format:Y-m-d'   /* 미래 날짜도 ( 12-03 ) */,
            'check_type'    => ['required', Rule::in(array_keys(EquipmentCheck::TYPES))],
            'result'        => ['required', Rule::in(array_keys(EquipmentCheck::RESULTS))],
            'checker'       => 'nullable|string|max:100',
            'content'       => 'nullable|string|max:500',
        ], ['check_date.before_or_equal' => '점검일은 오늘보다 늦을 수 없습니다.'],
           ['check_date' => '점검일', 'check_type' => '구분', 'result' => '결과', 'checker' => '점검자 · 업체', 'content' => '내용']);
        EquipmentCheck::create($v);
        return $this->show((int) $v['equipment_idx']);
    }

    public function checkDelete(Request $request) {
        $v = $request->validate(['equipment_check_idx' => 'required|integer']);
        $c = EquipmentCheck::find($v['equipment_check_idx']) ?? abort(404, '점검 이력을 찾을 수 없습니다.');
        $idx = (int) $c->equipment_idx;
        $c->delete();
        return $this->show($idx);
    }

    // ---- 쿼리 ----

    private function baseQuery() {
        $stat = DB::table('equipment_check')->groupBy('equipment_idx')->selectRaw('equipment_idx, COUNT(*) AS check_count, MAX(check_date) AS last_date');
        return DB::table('equipment as e')
            ->leftJoinSub($stat, 's', 's.equipment_idx', '=', 'e.equipment_idx')
            ->leftJoin('account_member as m', 'm.account_idx', '=', 'e.manager_idx')
            ->leftJoin('account_member as m2', 'm2.account_idx', '=', 'e.sub_manager_idx')
            ->select('e.equipment_idx', 'e.equipment_code', 'e.equipment_name', 'e.line_code', 'e.purchase_date', 'e.check_cycle', 'e.check_base', 'e.is_use', 'e.remark',
                'm.user_name as manager_name', 'm2.user_name as sub_manager_name', DB::raw('COALESCE(s.check_count, 0) AS check_count'), 's.last_date',
                DB::raw("(SELECT c.result FROM equipment_check c WHERE c.equipment_idx = e.equipment_idx ORDER BY c.check_date DESC, c.equipment_check_idx DESC LIMIT 1) AS last_result")
            );
    }

    private function toRow($r, $lines): array {
        $next   = CheckSchedule::next($r->check_cycle, $r->check_base)?->toDateString();
        $missed = $r->is_use === 'Y' ? CheckSchedule::missed($r->check_cycle, $r->check_base, $r->last_date) : null;
        return [
            'equipment_idx' => (int) $r->equipment_idx, 'equipment_code' => $r->equipment_code, 'equipment_name' => $r->equipment_name,
            'line_name' => $r->line_code ? ($lines[$r->line_code] ?? $r->line_code) : null,
            'manager_name' => $r->manager_name, 'sub_manager_name' => $r->sub_manager_name, 'purchase_date' => $r->purchase_date,
            'check_cycle' => $r->check_cycle, 'check_base' => $r->check_base, 'check_text' => CheckSchedule::text($r->check_cycle, $r->check_base),
            'is_use' => $r->is_use, 'remark' => $r->remark,
            'check_count' => (int) $r->check_count, 'last_date' => $r->last_date,
            'last_result' => $r->last_result, 'last_result_label' => $r->last_result ? (EquipmentCheck::RESULTS[$r->last_result] ?? $r->last_result) : null,
            'next_date' => $next, 'missed_date' => $missed, 'overdue' => $missed !== null,
        ];
    }

    private function checksOf(int $equipmentIdx): array {
        return DB::table('equipment_check as c')->leftJoin('account_member as a', 'a.account_idx', '=', 'c.create_account_idx')
            ->where('c.equipment_idx', $equipmentIdx)->orderByDesc('c.check_date')->orderByDesc('c.equipment_check_idx')
            ->get(['c.equipment_check_idx', 'c.check_date', 'c.check_type', 'c.result', 'c.checker', 'c.content', 'c.create_datetime', 'a.user_name as created_by'])
            ->map(fn ($c) => [
                'check_idx' => (int) $c->equipment_check_idx, 'check_date' => $c->check_date,
                'check_type' => $c->check_type, 'check_type_label' => EquipmentCheck::TYPES[$c->check_type] ?? $c->check_type,
                'result' => $c->result, 'result_label' => EquipmentCheck::RESULTS[$c->result] ?? $c->result,
                'checker' => $c->checker, 'content' => $c->content, 'created_by' => $c->created_by, 'created_at' => substr((string) $c->create_datetime, 0, 16),
            ])->all();
    }
}
