<?php

namespace MesCore\Quality\Controllers;

use MesCore\Http\Controller;
use MesCore\Http\Concerns\SearchesKeyword;
use MesCore\Quality\Services\DefectService;
use MesCore\Quality\Services\DefectQuery;
use MesCore\Basic\Models\SystemCode;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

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
}
