<?php

namespace MesCore\Config\Controllers;

use MesCore\Http\Controller;
use MesCore\Auth\Models\User;
use MesCore\Config\Models\Equipment;
use MesCore\Config\Models\ProcessEquipment;
use MesCore\Basic\Models\SystemCode;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;

// 설비관리 ( BAS-07 )
//   등록만 한다 ( 설비보전·유휴관리는 Phase 3 ). 삭제는 미사용 처리( is_use = N, ADR 0019 )
//   물림 손실( setup_loss )은 여기가 아니라 공정관리의 공정 × 설비 에 있다
class EquipmentController extends Controller {
    use \MesCore\Http\Concerns\SearchesKeyword;   // 검색 조건 ( 11-30 )

    private const ATTRIBUTES = [
        'equipment_code' => '설비코드',
        'equipment_name' => '설비명',
        'line_code'       => '라인',
        'plc_code'        => 'PLC 코드',
        'manager_idx'     => '설비담당자( 정 )',
        'sub_manager_idx' => '설비담당자( 부 )',
        'purchase_date'   => '구매일자',
        'purchase_cost'   => '구매비용',
        'check_cycle'     => '점검 기준',
        'check_base'      => '점검 기준날짜',
        'is_use'         => '사용 여부',
        'remark'         => '비고',
    ];

    // PLC 코드는 관리자( 레벨 0 · 1 — AdminAuth 와 같은 기준 )만 보고 고친다 ( 11-25 · MES_1125 #3 )
    private function isAdmin(): bool {
        return (int) (Auth::user()?->user_level ?? 99) <= 1;
    }

    // ---- 설비 위치 지정 ( 11-30 · 배치도 한 장 — equipment_layout ) ----
    public const LAYOUT_W = 1600;   // 기준 좌표 ( 화면은 비율로 줄여 그린다 )
    public const LAYOUT_H = 900;

    // 배치도 : 사용 중 설비 전체 + 놓인 박스 ( 미사용 설비의 박스는 기록만 남기고 보내지 않는다 )
    public function layout() {
        $equipments = Equipment::where('is_use', 'Y')->orderBy('equipment_name')->get(['equipment_idx', 'equipment_code', 'equipment_name']);
        $useIds     = $equipments->pluck('equipment_idx')->flip();
        $boxes      = \Illuminate\Support\Facades\DB::table('equipment_layout')->orderBy('sort_order')->orderBy('equipment_layout_idx')->get()
            ->filter(fn ($b) => $b->kind === 'ZONE' || isset($useIds[$b->equipment_idx]))
            ->map(fn ($b) => ['kind' => $b->kind, 'equipment_idx' => $b->equipment_idx, 'label' => $b->label, 'x' => (int) $b->x, 'y' => (int) $b->y, 'w' => (int) $b->w, 'h' => (int) $b->h])
            ->values();
        return response()->json(['width' => self::LAYOUT_W, 'height' => self::LAYOUT_H, 'equipments' => $equipments, 'boxes' => $boxes]);
    }

    // 저장 : 화면의 박스 그대로 통째로 바꿔 쓴다 ( 한 트랜잭션 ) — 미사용 설비의 박스는 남겨 둔다 ( 다시 사용하면 원래 자리 )
    public function saveLayout(Request $request) {
        $v = $request->validate([
            'boxes'                 => 'present|array|max:1000',
            'boxes.*.kind'          => 'required|in:EQUIP,ZONE',
            'boxes.*.equipment_idx' => 'required_if:boxes.*.kind,EQUIP|nullable|integer|distinct|exists:equipment,equipment_idx',
            'boxes.*.label'         => 'nullable|string|max:60',
            'boxes.*.x'             => 'required|integer|min:0|max:' . self::LAYOUT_W,
            'boxes.*.y'             => 'required|integer|min:0|max:' . self::LAYOUT_H,
            'boxes.*.w'             => 'required|integer|min:20|max:' . self::LAYOUT_W,
            'boxes.*.h'             => 'required|integer|min:20|max:' . self::LAYOUT_H,
        ], [], ['boxes.*.equipment_idx' => '설비', 'boxes.*.label' => '구역 글자']);

        $DB  = \Illuminate\Support\Facades\DB::class;
        $now = now();
        $me  = (int) Auth::id();
        $DB::transaction(function () use ($v, $DB, $now, $me) {
            $unused = Equipment::where('is_use', 'N')->pluck('equipment_idx');
            $DB::table('equipment_layout')->where(fn ($q) => $q->where('kind', 'ZONE')->orWhereNotIn('equipment_idx', $unused))->delete();
            $keep = $DB::table('equipment_layout')->pluck('equipment_idx')->flip();   // 남겨 둔 미사용 설비
            $rows = [];
            foreach (array_values($v['boxes']) as $i => $b) {
                $isEq = $b['kind'] === 'EQUIP';
                if ($isEq && isset($keep[$b['equipment_idx']])) continue;
                $rows[] = [
                    'kind' => $b['kind'], 'equipment_idx' => $isEq ? $b['equipment_idx'] : null, 'label' => $isEq ? null : (trim((string) ($b['label'] ?? '')) ?: null),
                    'x' => $b['x'], 'y' => $b['y'], 'w' => $b['w'], 'h' => $b['h'], 'sort_order' => $i,
                    'create_account_idx' => $me, 'create_datetime' => $now,
                ];
            }
            foreach (array_chunk($rows, 200) as $chunk) $DB::table('equipment_layout')->insert($chunk);
        });
        return response()->json(['message' => 'Success']);
    }

    // 목록 : 검색어( 코드·명 ) + 사용 여부. 이 설비를 쓰는 공정 수 포함
    public function list(Request $request) {
        $validated = $request->validate([
            'keyword' => 'nullable|string|max:100',
            'is_use'  => 'nullable|in:Y,N',
        ]);

        $equipments = Equipment::query()
            ->tap(fn ($q) => $this->applyKeyword($q, $validated['keyword'] ?? null, [   // 검색 조건 ( 11-30 · 통합검색 = 전부 )
                'equipment_code' => fn ($q, $kw) => $q->where('equipment_code', 'like', $kw),
                'equipment_name' => fn ($q, $kw) => $q->where('equipment_name', 'like', $kw),
            ]))
            ->when($validated['is_use'] ?? null, fn ($q, $isUse) => $q->where('is_use', $isUse))
            ->orderBy('equipment_code')
            ->get();

        $processCounts = ProcessEquipment::selectRaw('equipment_idx, COUNT(*) c')
            ->whereIn('equipment_idx', $equipments->pluck('equipment_idx'))
            ->groupBy('equipment_idx')
            ->pluck('c', 'equipment_idx');

        $names = User::namesFor($equipments->pluck('manager_idx')->merge($equipments->pluck('sub_manager_idx')));
        $lines = SystemCode::where('system_code_group_key', 'EQUIPMENT_LINE')->pluck('system_code_name', 'system_code_key');   // 라인 이름 ( 11-25 )
        $equipments->each(function (Equipment $e) use ($processCounts, $names, $lines) {
            $e->line_name         = $e->line_code ? ($lines[$e->line_code] ?? $e->line_code) : null;
            $e->process_count     = (int) ($processCounts[$e->equipment_idx] ?? 0);
            $e->manager_name      = $names[$e->manager_idx] ?? null;      // 설비담당자( 정 ) 이름 ( 11-19 )
            $e->sub_manager_name  = $names[$e->sub_manager_idx] ?? null;
            $e->check_text        = $e->checkText();                       // 점검 기준 글자
            $e->next_check_date   = $e->nextCheckDate()?->toDateString();   // 다음 점검일 ( 월간 : 없는 날은 말일 )
        });
        if (!$this->isAdmin()) {
            $equipments->each->makeHidden('plc_code');
        }

        return response()->json([
            'equipments' => $equipments,
            // 설비담당자 선택지 = 사용자관리의 사용 중 사용자 ( 시스템 계정 제외 )
            'users'      => User::pickable()->orderBy('user_name')->get(['account_idx', 'user_id', 'user_name']),
        ]);
    }

    // 등록/수정 ( equipment_idx 있으면 수정 )
    public function save(Request $request) {
        $idx       = $request->input('equipment_idx');
        $equipment = $idx ? Equipment::find($idx) : new Equipment();
        if ($idx && !$equipment) {
            return response()->json(['message' => 'NotFound'], 404);
        }

        $validated = $request->validate([
            'equipment_code' => ['required', 'string', 'max:30', Rule::unique('equipment', 'equipment_code')->ignore($idx, 'equipment_idx')],
            'equipment_name' => 'required|string|max:60',
            'line_code'       => 'nullable|string|max:100',
            'plc_code'        => 'nullable|string|max:50',
            'manager_idx'     => ['nullable', 'integer', User::pickableRule()],
            'sub_manager_idx' => ['nullable', 'integer', User::pickableRule(), 'different:manager_idx'],
            'purchase_date'   => 'nullable|date_format:Y-m-d',
            'purchase_cost'   => 'nullable|numeric|min:0|max:999999999999999',
            'check_cycle'     => ['required', Rule::in(array_keys(Equipment::CHECK_CYCLES))],
            'check_base'      => 'nullable|string|max:10',
            'is_use'         => 'required|in:Y,N',
            'remark'         => 'nullable|string|max:2000',
        ], ['sub_manager_idx.different' => '설비담당자( 부 )는 ( 정 )과 다른 사람이어야 합니다.'], self::ATTRIBUTES);

        // 점검 기준날짜 : 점검 기준에 맞는 값만 ( 미지정이면 비운다 )
        $base = trim((string) ($validated['check_base'] ?? ''));
        $bad  = match ($validated['check_cycle']) {
            'WEEKLY'  => !array_key_exists($base, Equipment::WEEKDAYS),
            'MONTHLY' => !ctype_digit($base) || (int) $base < 1 || (int) $base > 31,
            'YEARLY'  => !preg_match('/^\d{4}-\d{2}-\d{2}$/', $base) || !checkdate((int) substr($base, 5, 2), (int) substr($base, 8, 2), (int) substr($base, 0, 4)),
            default   => false,
        };
        if ($bad) {
            throw \Illuminate\Validation\ValidationException::withMessages(['check_base' => [match ($validated['check_cycle']) {
                'WEEKLY' => '점검 요일을 고르세요.', 'MONTHLY' => '점검 날( 1 ~ 31일 )을 고르세요.', default => '점검 기준날짜를 고르세요.',
            }]]);
        }
        $validated['check_base'] = $validated['check_cycle'] === 'NONE' ? null : (string) ($validated['check_cycle'] === 'MONTHLY' ? (int) $base : $base);

        // PLC 코드 : 관리자가 아니면 받지 않는다 ( 기존 값 그대로 )
        if (!$this->isAdmin()) {
            unset($validated['plc_code']);
        }

        try {
            $equipment->fill($validated)->save();
            $fresh = $equipment->fresh();
            if (!$this->isAdmin()) {
                $fresh->makeHidden('plc_code');
            }

            return response()->json(['message' => 'Success', 'equipment' => $fresh], 200);
        } catch (\Throwable $e) {
            Log::error('설비 저장 실패 : ' . $e->getMessage());

            return response()->json(['message' => 'Failed'], 500);
        }
    }

    // 선택 삭제 = 미사용 처리 ( 소프트 삭제 ). 이미 미사용은 건너뛰고, 대상이 하나도 없으면 404
    //   공정에 연결된 설비도 미사용 처리는 허용 ( 기존 공정의 설비 목록에는 남고, 새로 고를 수는 없음 )
    public function deleteMany(Request $request) {
        $validated = $request->validate([
            'equipment_idxs'   => 'required|array|min:1',
            'equipment_idxs.*' => 'integer',
        ]);

        $idxs = array_values(array_unique($validated['equipment_idxs']));

        if (!Equipment::whereIn('equipment_idx', $idxs)->exists()) {
            return response()->json(['message' => 'NotFound'], 404);
        }

        try {
            $changed = 0;
            Equipment::whereIn('equipment_idx', $idxs)->where('is_use', 'Y')->get()
                ->each(function (Equipment $equipment) use (&$changed) {
                    $equipment->is_use = 'N';
                    $equipment->save();
                    $changed++;
                });

            return response()->json(['message' => 'Success', 'changed' => $changed], 200);
        } catch (\Throwable $e) {
            Log::error('설비 미사용 처리 실패 : ' . $e->getMessage());

            return response()->json(['message' => 'Failed'], 500);
        }
    }
}
