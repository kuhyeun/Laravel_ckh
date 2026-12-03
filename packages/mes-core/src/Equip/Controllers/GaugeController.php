<?php

namespace MesCore\Equip\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use MesCore\Auth\Models\User;
use MesCore\Config\Models\Equipment;
use MesCore\Config\Services\CodeGenerator;
use MesCore\Equip\Models\Gauge;
use MesCore\Equip\Models\GaugeCheck;
use MesCore\Http\Controller;
use MesCore\Support\CheckSchedule;

// 계측기 관리 ( 12-01 · 설비관리 > 계측기 관리 9002 — Equip/GaugeManage )
//   목록 : 계측기 정보 + 점검 이력 건수 · 마지막 점검( 일 · 결과 ) · 다음 점검일
//   점검 기준 · 기준날짜 ( 12-01 · 설비관리와 같다 — Support/CheckSchedule ) : 다음 점검일 = 오늘 이후 처음 오는 예정일
//   미점검 ( overdue ) = 오늘보다 앞선 마지막 예정일 이후 점검 이력이 없음 ( 등록 전 예정일은 보지 않는다 )
//   점검 이력은 한 줄씩 쌓는다 ( 고치지 않음 — 지우고 다시 ) · 삭제 = 미사용 ( 이력은 남김 )
class GaugeController extends Controller {
    use \MesCore\Http\Concerns\SearchesKeyword;

    public function formData() {
        return response()->json([
            'users'      => User::pickable()->orderBy('user_name')->get(['account_idx', 'user_id', 'user_name']),
            'equipments' => Equipment::where('is_use', 'Y')->orderBy('equipment_code')->get(['equipment_idx', 'equipment_code', 'equipment_name']),
            'types'      => GaugeCheck::TYPES,
            'results'    => GaugeCheck::RESULTS,
        ]);
    }

    public function list(Request $request) {
        $v = $request->validate([
            'keyword'      => 'nullable|string|max:100',
            'is_use'       => 'nullable|in:Y,N',
            'overdue_only' => 'nullable|in:0,1',
        ]);
        $rows = $this->baseQuery()
            ->tap(fn ($q) => $this->applyKeyword($q, $v['keyword'] ?? null, [
                'gauge_no'   => fn ($q, $kw) => $q->where('g.gauge_no', 'like', $kw),
                'gauge_name' => fn ($q, $kw) => $q->where('g.gauge_name', 'like', $kw),
                'model'      => fn ($q, $kw) => $q->where('g.model', 'like', $kw),
                'serial_no'  => fn ($q, $kw) => $q->where('g.serial_no', 'like', $kw),
                'location'   => fn ($q, $kw) => $q->where('g.location', 'like', $kw),
            ]))
            ->when($v['is_use'] ?? null, fn ($q, $u) => $q->where('g.is_use', $u))
            ->orderBy('g.gauge_no')
            ->get()
            ->map(fn ($r) => $this->toRow($r));
        if (($v['overdue_only'] ?? '0') === '1') {
            $rows = $rows->filter(fn ($r) => $r['overdue'])->values();
        }
        return response()->json(['rows' => $rows]);
    }

    // 상세 : 계측기 + 점검 이력 ( 최근 먼저 )
    public function show(int $gaugeIdx) {
        $r = $this->baseQuery()->where('g.gauge_idx', $gaugeIdx)->first() ?? abort(404, '계측기를 찾을 수 없습니다.');
        return response()->json(['gauge' => $this->toRow($r), 'checks' => $this->checksOf($gaugeIdx)]);
    }

    public function save(Request $request) {
        $v = $request->validate([
            'gauge_idx'         => 'nullable|integer',
            'gauge_no'          => 'nullable|string|max:40',
            'gauge_name'        => 'required|string|max:100',
            'model'             => 'nullable|string|max:100',
            'maker'             => 'nullable|string|max:100',
            'serial_no'         => 'nullable|string|max:100',
            'measure_range'     => 'nullable|string|max:100',
            'accuracy'          => 'nullable|string|max:50',
            'location'          => 'nullable|string|max:100',
            'equipment_idx'     => 'nullable|integer|exists:equipment,equipment_idx',
            'manager_idx'       => 'nullable|integer|exists:account_member,account_idx',
            'purchase_date'     => 'nullable|date_format:Y-m-d',
            'check_cycle'       => ['required', Rule::in(array_keys(CheckSchedule::CYCLES))],
            'check_base'        => 'nullable|string|max:10',
            'is_use'            => 'required|in:Y,N',
            'remark'            => 'nullable|string|max:500',
        ], [], [
            'gauge_no' => '관리번호', 'gauge_name' => '계측기명', 'model' => '규격 · 모델', 'maker' => '제조사', 'serial_no' => '시리얼번호',
            'measure_range' => '측정 범위', 'accuracy' => '정밀도', 'location' => '사용 위치', 'equipment_idx' => '사용 설비', 'manager_idx' => '담당자',
            'purchase_date' => '구입일', 'check_cycle' => '점검 기준', 'check_base' => '점검 기준날짜', 'remark' => '비고',
        ]);
        $v['check_base'] = CheckSchedule::normalizeBase($v['check_cycle'], $v['check_base'] ?? null);
        $gauge = !empty($v['gauge_idx']) ? Gauge::find($v['gauge_idx']) : new Gauge();
        if (!$gauge) abort(404, '계측기를 찾을 수 없습니다.');

        $no = trim((string) ($v['gauge_no'] ?? ''));
        if ($no === '') $no = $gauge->exists ? $gauge->gauge_no : CodeGenerator::gauge();
        if (Gauge::where('gauge_no', $no)->when($gauge->exists, fn ($q) => $q->whereKeyNot($gauge->gauge_idx))->exists()) {
            throw ValidationException::withMessages(['gauge_no' => ['이미 쓰는 관리번호입니다.']]);
        }
        $gauge->fill(array_merge(collect($v)->except(['gauge_idx', 'gauge_no'])->all(), ['gauge_no' => $no]))->save();

        return response()->json(['message' => 'Success', 'gauge' => ['gauge_idx' => $gauge->gauge_idx, 'gauge_no' => $gauge->gauge_no]]);
    }

    // 삭제 = 미사용
    public function delete(Request $request) {
        $v = $request->validate(['gauge_idxs' => 'required|array|min:1', 'gauge_idxs.*' => 'integer']);
        $changed = Gauge::whereIn('gauge_idx', $v['gauge_idxs'])->where('is_use', 'Y')->get()
            ->each(function (Gauge $g) { $g->is_use = 'N'; $g->save(); })->count();
        return response()->json(['message' => 'Success', 'changed' => $changed]);
    }

    // 점검 이력 한 줄 더하기
    public function checkAdd(Request $request) {
        $v = $request->validate([
            'gauge_idx'  => 'required|integer|exists:gauge,gauge_idx',
            'check_date' => 'required|date_format:Y-m-d'   /* 미래 날짜도 ( 12-03 ) */,
            'check_type' => ['required', Rule::in(array_keys(GaugeCheck::TYPES))],
            'result'     => ['required', Rule::in(array_keys(GaugeCheck::RESULTS))],
            'checker'    => 'nullable|string|max:100',
            'content'    => 'nullable|string|max:500',
        ], ['check_date.before_or_equal' => '점검일은 오늘보다 늦을 수 없습니다.'],
           ['check_date' => '점검일', 'check_type' => '구분', 'result' => '결과', 'checker' => '점검자 · 기관', 'content' => '내용']);
        GaugeCheck::create($v);
        return $this->show((int) $v['gauge_idx']);
    }

    // 점검 이력 한 줄 지우기 ( 잘못 넣은 줄 )
    public function checkDelete(Request $request) {
        $v = $request->validate(['gauge_check_idx' => 'required|integer']);
        $c = GaugeCheck::find($v['gauge_check_idx']) ?? abort(404, '점검 이력을 찾을 수 없습니다.');
        $gaugeIdx = (int) $c->gauge_idx;
        $c->delete();
        return $this->show($gaugeIdx);
    }

    // ---- 쿼리 ----

    private function baseQuery() {
        $stat = DB::table('gauge_check')->groupBy('gauge_idx')->selectRaw('gauge_idx, COUNT(*) AS check_count, MAX(check_date) AS last_date');
        return DB::table('gauge as g')
            ->leftJoinSub($stat, 's', 's.gauge_idx', '=', 'g.gauge_idx')
            ->leftJoin('equipment as e', 'e.equipment_idx', '=', 'g.equipment_idx')
            ->leftJoin('account_member as m', 'm.account_idx', '=', 'g.manager_idx')
            ->select('g.*', 'e.equipment_name', 'm.user_name as manager_name', DB::raw('COALESCE(s.check_count, 0) AS check_count'), 's.last_date',
                // 마지막 점검의 결과 ( 같은 날 여럿이면 나중에 넣은 것 )
                DB::raw("(SELECT c.result FROM gauge_check c WHERE c.gauge_idx = g.gauge_idx ORDER BY c.check_date DESC, c.gauge_check_idx DESC LIMIT 1) AS last_result"));
    }

    private function toRow($r): array {
        $next   = CheckSchedule::next($r->check_cycle, $r->check_base)?->toDateString();
        $missed = $r->is_use === 'Y' ? CheckSchedule::missed($r->check_cycle, $r->check_base, $r->last_date, $r->create_datetime) : null;
        return [
            'gauge_idx' => (int) $r->gauge_idx, 'gauge_no' => $r->gauge_no, 'gauge_name' => $r->gauge_name, 'model' => $r->model, 'maker' => $r->maker,
            'serial_no' => $r->serial_no, 'measure_range' => $r->measure_range, 'accuracy' => $r->accuracy, 'location' => $r->location,
            'equipment_idx' => $r->equipment_idx ? (int) $r->equipment_idx : null, 'equipment_name' => $r->equipment_name,
            'manager_idx' => $r->manager_idx ? (int) $r->manager_idx : null, 'manager_name' => $r->manager_name,
            'purchase_date' => $r->purchase_date, 'check_cycle' => $r->check_cycle, 'check_base' => $r->check_base,
            'check_text' => CheckSchedule::text($r->check_cycle, $r->check_base),
            'is_use' => $r->is_use, 'remark' => $r->remark,
            'check_count' => (int) $r->check_count, 'last_date' => $r->last_date,
            'last_result' => $r->last_result, 'last_result_label' => $r->last_result ? (GaugeCheck::RESULTS[$r->last_result] ?? $r->last_result) : null,
            'next_date' => $next, 'missed_date' => $missed, 'overdue' => $missed !== null,
        ];
    }

    private function checksOf(int $gaugeIdx): array {
        return DB::table('gauge_check as c')->leftJoin('account_member as a', 'a.account_idx', '=', 'c.create_account_idx')
            ->where('c.gauge_idx', $gaugeIdx)->orderByDesc('c.check_date')->orderByDesc('c.gauge_check_idx')
            ->get(['c.gauge_check_idx', 'c.check_date', 'c.check_type', 'c.result', 'c.checker', 'c.content', 'c.create_datetime', 'a.user_name as created_by'])
            ->map(fn ($c) => [
                'check_idx' => (int) $c->gauge_check_idx, 'check_date' => $c->check_date,
                'check_type' => $c->check_type, 'check_type_label' => GaugeCheck::TYPES[$c->check_type] ?? $c->check_type,
                'result' => $c->result, 'result_label' => GaugeCheck::RESULTS[$c->result] ?? $c->result,
                'checker' => $c->checker, 'content' => $c->content, 'created_by' => $c->created_by, 'created_at' => substr((string) $c->create_datetime, 0, 16),
            ])->all();
    }
}
