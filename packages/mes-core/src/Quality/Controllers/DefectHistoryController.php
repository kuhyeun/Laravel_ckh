<?php

namespace MesCore\Quality\Controllers;

use MesCore\Http\Controller;
use MesCore\Http\Concerns\SearchesKeyword;
use MesCore\Quality\Services\DefectService;
use MesCore\Quality\Services\DefectQuery;
use MesCore\Basic\Controllers\CodeController;
use MesCore\Basic\Models\SystemCode;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

// 품목별 불량이력 ( 6004 · QUA-05 ) — docs/screens/70-품질.md §4
//   입고 · 공정 · 출하 검사의 불량( defect )을 한 목록으로. 집계 · 차트는 화면이 이 목록으로 계산한다
//   기간 = 발생 일시 · 한 번에 MAX_ROWS 까지 ( 넘으면 truncated — 조건을 좁히게 )
//   근거 번호 : 입고 = 입고번호 · 공정 = 품목 줄 번호 · 출고 = 출하번호 - 줄
class DefectHistoryController extends Controller {
    use SearchesKeyword;

    private const MAX_ROWS = 5000;

    public function list(Request $request) {
        $v = $request->validate([
            'from'          => 'nullable|date_format:Y-m-d',
            'to'            => 'nullable|date_format:Y-m-d|after_or_equal:from',
            'keyword'       => 'nullable|string|max:100',
            'insp_type'     => ['nullable', Rule::in(['INCOMING', 'PROCESS', 'SHIPPING', 'SUBCON'])],
            'defect_type'   => 'nullable|string|max:30',
            'with_canceled' => 'nullable|in:0,1',
        ], [], ['from' => '시작일', 'to' => '종료일']);

        $q = DefectQuery::base()->orderByDesc('d.occurred_at')->orderByDesc('d.defect_idx');   // 조회 · 행 모양은 공용 ( 12-01 · 검사불량이력과 같이 )

        if (!empty($v['from']))        $q->where('d.occurred_at', '>=', $v['from'] . ' 00:00:00');
        if (!empty($v['to']))          $q->where('d.occurred_at', '<=', $v['to'] . ' 23:59:59');
        if (!empty($v['insp_type']))   $q->where('d.insp_type', $v['insp_type']);
        if (!empty($v['defect_type'])) $q->where('d.defect_type_code', $v['defect_type']);
        if (($v['with_canceled'] ?? '0') !== '1') $q->where('d.is_canceled', 'N');
        $this->applyKeyword($q, $v['keyword'] ?? null, DefectQuery::keywordFields());

        $rows = $q->limit(self::MAX_ROWS + 1)->get();
        $truncated = $rows->count() > self::MAX_ROWS;

        return response()->json([
            'rows' => $rows->take(self::MAX_ROWS)->map(fn ($r) => DefectQuery::row($r))->values(),
            'truncated' => $truncated,
            'max_rows'  => self::MAX_ROWS,
        ]);
    }

    public function formData() {
        return response()->json([
            'today'        => now()->toDateString(),
            'defect_types' => SystemCode::where('system_code_group_key', DefectService::TYPE_GROUP)->where('is_use', 'Y')->orderBy('sort_order')
                ->get(['system_code_key as value', 'system_code_name as label']),
        ]);
    }

    // ---- 불량유형 ( 코드관리 DEFECT_TYPE ) — 12-08 이 화면에서도 등록 · 수정 · 삭제 ----

    // 미사용까지 모두
    public function types() {
        return response()->json(['codes' => SystemCode::where('system_code_group_key', DefectService::TYPE_GROUP)->orderBy('sort_order')->orderBy('system_code_key')
            ->get(['system_code_idx', 'system_code_key', 'system_code_name', 'system_code_desc', 'sort_order', 'is_use'])]);
    }

    // 저장은 코드관리와 같은 길( CodeController::saveCodes ) — 여기서는 불량유형 그룹만 · 코드키는 새 줄만
    public function typeSave(Request $request, CodeController $codes) {
        $request->validate([
            'rows'                   => 'required|array|min:1|max:200',
            'rows.*'                 => 'array',
            'rows.*.system_code_idx' => 'nullable|integer',
            'rows.*.system_code_key' => 'required|string|max:30',   // defect.defect_type_code 길이
        ], [], ['rows.*.system_code_key' => '코드키']);

        $rows  = array_values($request->input('rows'));
        $saved = SystemCode::where('system_code_group_key', DefectService::TYPE_GROUP)->get()->keyBy('system_code_idx');
        foreach ($rows as $i => $row) {
            $idx = $row['system_code_idx'] ?? null;
            if ($idx) {
                $code = $saved->get((int) $idx);
                if (!$code) throw ValidationException::withMessages(["rows.{$i}.system_code_key" => ['불량유형이 아닌 코드입니다. 창을 다시 열어 주세요.']]);
                if ($code->system_code_key !== $row['system_code_key']) throw ValidationException::withMessages(["rows.{$i}.system_code_key" => ['코드키는 등록 후 변경할 수 없습니다.']]);
                $rows[$i]['system_code_value'] = $code->system_code_value;   // 창에 없는 칸은 그대로
            }
            $rows[$i]['system_code_group_key'] = DefectService::TYPE_GROUP;
        }
        $request->merge(['rows' => $rows]);

        return $codes->saveCodes($request);
    }

    // 삭제 = 미사용 ( ADR 0019 · CodeController::deleteCodes )
    public function typeDelete(Request $request, CodeController $codes) {
        $v = $request->validate([
            'system_code_idx' => ['required', 'integer', Rule::exists('system_code', 'system_code_idx')->where('system_code_group_key', DefectService::TYPE_GROUP)],
        ]);
        $request->merge(['system_code_idxs' => [$v['system_code_idx']]]);

        return $codes->deleteCodes($request);
    }
}
