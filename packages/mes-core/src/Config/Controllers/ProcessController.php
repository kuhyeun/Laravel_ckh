<?php

namespace MesCore\Config\Controllers;

use MesCore\Http\Controller;
use MesCore\Config\Models\Equipment;
use MesCore\Config\Models\Partner;
use MesCore\Config\Models\Process;
use MesCore\Config\Models\ProcessEquipment;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

// 공정관리 ( BAS-04 )
//   공정 + 사용 가능 설비 N 을 한 번에 저장한다 ( 한 트랜잭션 )
//   시스템 기본 공정 4종( is_system = Y )은 표시만 한다 — 일반 공정과 같이 수정·미사용 처리 가능
//     ( "완료만 처리" 규칙은 작업지시·실적 기능 개발 시 is_system / system_key 로 적용 )
//   삭제는 미사용 처리( is_use = N, ADR 0019 )
class ProcessController extends Controller {
    use \MesCore\Http\Concerns\SearchesKeyword;   // 검색 조건 ( 11-30 )

    private const ATTRIBUTES = [
        'process_code'               => '공정코드',
        'process_name'               => '공정명',
        'process_type'               => '공정 구분',
        'class_code'                 => '구분 코드',
        'inspection_kind'            => '검사 종류',
        'default_partner_idx'        => '기본 외주처',
        'is_use'                     => '사용 여부',
        'remark'                     => '비고',
        'equipments.*.equipment_idx' => '설비',
        'equipments.*.is_default'    => '기본 설비',
        'equipments.*.setup_loss'    => '물림·세팅 손실',
    ];

    // 목록 : 검색어( 코드·명 ) + 공정 구분 + 사용 여부. 설비 수 · 기본 설비명 포함
    public function list(Request $request) {
        $validated = $request->validate([
            'keyword'      => 'nullable|string|max:100',
            'process_type' => ['nullable', Rule::in(Process::TYPES)],
            'is_use'       => 'nullable|in:Y,N',
        ]);

        $processes = Process::query()
            ->withCount('equipments')
            ->with(['equipments' => fn ($q) => $q->where('is_default', 'Y')->with('equipment:equipment_idx,equipment_name'), 'defaultPartner:partner_idx,partner_name'])
            ->tap(fn ($q) => $this->applyKeyword($q, $validated['keyword'] ?? null, [   // 검색 조건 ( 11-30 · 통합검색 = 전부 )
                'process_code' => fn ($q, $kw) => $q->where('process_code', 'like', $kw),
                'process_name' => fn ($q, $kw) => $q->where('process_name', 'like', $kw),
            ]))
            ->when($validated['process_type'] ?? null, fn ($q, $type) => $q->where('process_type', $type))
            ->when($validated['is_use'] ?? null, fn ($q, $isUse) => $q->where('is_use', $isUse))
            // 시스템 공정을 위로
            ->orderByRaw("CASE WHEN is_system = 'Y' THEN 0 ELSE 1 END")
            ->orderBy('process_code')
            ->get()
            ->map(function (Process $p) {
                $row = $p->only([
                    'process_idx', 'process_code', 'process_name', 'process_type', 'class_code',
                    'inspection_kind', 'insp_first', 'insp_middle', 'insp_last', 'is_system', 'system_key', 'is_use', 'remark', 'default_partner_idx',
                ]);
                $row['default_partner_name']   = $p->defaultPartner?->partner_name;
                $row['equipments_count']       = $p->equipments_count;
                $row['default_equipment_name'] = $p->equipments->first()?->equipment?->equipment_name;
                return $row;
            });

        return response()->json(['processes' => $processes]);
    }

    // 단건 : 사용 가능 설비 포함
    public function show(int $processIdx) {
        $process = Process::with('equipments.equipment')->find($processIdx);
        if (!$process) {
            return response()->json(['message' => 'NotFound'], 404);
        }

        return response()->json(['process' => $this->toPayload($process)]);
    }

    // 공정 등록 화면용 설비 선택지 ( 설비관리 권한 없이도 공정 화면에서 고를 수 있도록 공정 권한으로 제공 )
    //   사용 중 설비만. 기존 공정에 연결된 미사용 설비는 화면이 현재 값으로 보여준다
    public function equipmentOptions() {
        $equipments = Equipment::select('equipment_idx', 'equipment_code', 'equipment_name')
            ->where('is_use', 'Y')
            ->orderBy('equipment_code')
            ->get();

        return response()->json(['equipments' => $equipments]);
    }

    // 외주 공정의 기본 외주처 선택지 ( 11-25 ) — 사용 중 외주처 · 거래처 권한 없이 공정 권한으로
    public function partnerOptions() {
        $partners = Partner::where('is_subcon', 'Y')->where('is_use', 'Y')->orderBy('partner_name')->forPicker()->get();

        return response()->json(['partners' => $partners]);
    }

    // 등록/수정 ( process_idx 있으면 수정 )
    //   equipments : [{ process_equipment_idx?, equipment_idx, is_default, setup_loss }]
    //   요청에 없는 기존 설비 연결은 삭제된다 ( 화면 목록 = 저장 결과 )
    public function save(Request $request) {
        $idx     = $request->input('process_idx');
        $process = $idx ? Process::find($idx) : new Process();
        if ($idx && !$process) {
            return response()->json(['message' => 'NotFound'], 404);
        }

        // 새 공정인데 공정코드를 비웠으면 자동으로 ( PR-01 … · CodeGenerator · 12-02 ) — 수정은 지금처럼 필수
        if (!$process->exists && trim((string) $request->input('process_code')) === '') {
            $request->merge(['process_code' => \MesCore\Config\Services\CodeGenerator::process()]);
        }
        $validated = $request->validate([
            'process_code'    => ['required', 'string', 'max:30', Rule::unique('process', 'process_code')->ignore($idx, 'process_idx')],
            'process_name'    => 'required|string|max:60',
            'process_type'    => ['required', Rule::in(Process::TYPES)],
            // E_PROC_CLASS_CODE : 영문 대문자 1~3자
            'class_code'      => ['nullable', 'string', 'regex:/^[A-Z]{1,3}$/'],
            'inspection_kind' => ['nullable', Rule::in(Process::INSPECTION_KINDS)],
            // 초 · 중 · 종 검사 기본값 ( 생산 · 설비생산 공정만 — 라우팅 · 작업지시가 받아 간다 · 11-18 )
            'insp_first'      => 'nullable|in:Y,N',
            'insp_middle'     => 'nullable|in:Y,N',
            'insp_last'       => 'nullable|in:Y,N',
            'default_partner_idx' => 'nullable|integer|exists:partner,partner_idx',
            'is_use'          => 'required|in:Y,N',
            'remark'          => 'nullable|string|max:2000',

            'equipments'                   => 'present|array',
            'equipments.*.equipment_idx'   => 'required|integer|distinct|exists:equipment,equipment_idx',
            'equipments.*.is_default'      => 'required|in:Y,N',
            'equipments.*.setup_loss'      => 'nullable|numeric|min:0|max:999999999999',
        ], [
            'class_code.regex'                    => '구분 코드는 영문 대문자 1~3자로 입력하세요.',
            'equipments.*.equipment_idx.distinct' => '같은 설비가 중복되었습니다.',
        ], self::ATTRIBUTES);

        $equipments = array_values($validated['equipments']);
        $errors     = [];

        // E_PROC_NO_EQUIP : 설비생산은 설비 1개 이상
        if ($validated['process_type'] === Process::TYPE_EQUIPMENT && count($equipments) === 0) {
            $errors['equipments'] = ['설비생산 공정은 사용 가능 설비를 1개 이상 등록하세요.'];
        }

        // E_PROC_MULTI_DEFAULT : 기본 설비는 하나
        if (collect($equipments)->where('is_default', 'Y')->count() > 1) {
            $errors['equipments'] = ['기본 설비는 하나만 지정할 수 있습니다.'];
        }

        // 새로 연결하는 설비는 사용 중이어야 함 ( 기존 연결이 미사용으로 내려간 경우는 유지 허용 )
        $currentEquipIdxs = $process->exists
            ? ProcessEquipment::where('process_idx', $process->process_idx)->pluck('equipment_idx')->flip()
            : collect();
        $activeEquipIdxs = Equipment::whereIn('equipment_idx', collect($equipments)->pluck('equipment_idx'))
            ->where('is_use', 'Y')->pluck('equipment_idx')->flip();
        foreach ($equipments as $i => $row) {
            if (!$currentEquipIdxs->has($row['equipment_idx']) && !$activeEquipIdxs->has($row['equipment_idx'])) {
                $errors["equipments.{$i}.equipment_idx"] = ['사용 중인 설비를 선택하세요.'];
            }
        }

        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        // 검사 공정은 일반 검사 하나뿐 ( 11-18 — 초중종은 생산 공정의 옵션으로 옮겼다 )
        $validated['inspection_kind'] = $validated['process_type'] === Process::TYPE_INSPECTION ? 'NORMAL' : null;
        // 초 · 중 · 종 기본값은 생산 · 설비생산 공정만 ( 시스템 공정 제외 )
        $iflOk = in_array($validated['process_type'], ['PRODUCTION', Process::TYPE_EQUIPMENT], true) && !$process->isSystem();
        foreach (['insp_first', 'insp_middle', 'insp_last'] as $k) {
            $validated[$k] = $iflOk && ($validated[$k] ?? 'N') === 'Y' ? 'Y' : 'N';
        }
        // 기본 외주처는 외주 공정만 ( 11-25 ) · 외주처만 — 저장된 값은 그 뒤 거래처 구분이 바뀌어도 그대로 둔다
        if ($validated['process_type'] !== Process::TYPE_SUBCON) {
            $validated['default_partner_idx'] = null;
        } elseif (!empty($validated['default_partner_idx'])
            && (int) $validated['default_partner_idx'] !== (int) $process->default_partner_idx
            && Partner::where('partner_idx', $validated['default_partner_idx'])->value('is_subcon') !== 'Y') {
            throw ValidationException::withMessages(['default_partner_idx' => ['외주처만 고를 수 있습니다.']]);
        }

        try {
            DB::transaction(function () use ($process, $validated, $equipments) {
                $process->fill(collect($validated)->except('equipments')->all())->save();
                $this->syncEquipments($process, $equipments);
            });

            $process = Process::with('equipments.equipment')->find($process->process_idx);

            return response()->json(['message' => 'Success', 'process' => $this->toPayload($process)], 200);
        } catch (\Throwable $e) {
            Log::error('공정 저장 실패 : ' . $e->getMessage());

            return response()->json(['message' => 'Failed'], 500);
        }
    }

    // 선택 삭제 = 미사용 처리 ( 소프트 삭제 )
    //   이미 미사용은 건너뜀. 대상이 하나도 없으면 404
    public function deleteMany(Request $request) {
        $validated = $request->validate([
            'process_idxs'   => 'required|array|min:1',
            'process_idxs.*' => 'integer',
        ]);

        $idxs = array_values(array_unique($validated['process_idxs']));

        if (!Process::whereIn('process_idx', $idxs)->exists()) {
            return response()->json(['message' => 'NotFound'], 404);
        }

        try {
            $changed = 0;
            Process::whereIn('process_idx', $idxs)->where('is_use', 'Y')->get()
                ->each(function (Process $process) use (&$changed) {
                    $process->is_use = 'N';
                    $process->save();
                    $changed++;
                });

            return response()->json(['message' => 'Success', 'changed' => $changed], 200);
        } catch (\Throwable $e) {
            Log::error('공정 미사용 처리 실패 : ' . $e->getMessage());

            return response()->json(['message' => 'Failed'], 500);
        }
    }

    // ---- 내부 ----

    // 설비 연결 동기화 : 같은 설비는 기존 행을 갱신( 설비 기준 매칭 ), 빠진 설비는 삭제
    private function syncEquipments(Process $process, array $rows): void {
        $existing = ProcessEquipment::where('process_idx', $process->process_idx)->get()->keyBy('equipment_idx');
        $keep     = [];

        foreach ($rows as $order => $row) {
            $link = $existing->get($row['equipment_idx'])
                ?? new ProcessEquipment(['process_idx' => $process->process_idx, 'equipment_idx' => $row['equipment_idx']]);

            $link->fill([
                'is_default' => $row['is_default'],
                'setup_loss' => $row['setup_loss'] ?? 0,
                'sort_order' => $order,
            ])->save();

            $keep[] = $link->process_equipment_idx;
        }

        ProcessEquipment::where('process_idx', $process->process_idx)
            ->whereNotIn('process_equipment_idx', $keep ?: [0])
            ->delete();

        // 후보에서 뺀 설비는 이 공정 줄( 라우팅 ① ② ③ )의 설비 지정에서도 뺀다 · 남은 설비의 우선순위를 1 부터 다시 ( 11-30 )
        $kept  = array_map(fn ($r) => (int) $r['equipment_idx'], $rows);
        $lines = DB::table('routing_line_equipment as le')->join('routing_line as rl', 'rl.routing_line_idx', '=', 'le.routing_line_idx')
            ->where('rl.process_idx', $process->process_idx)->whereNotIn('le.equipment_idx', $kept ?: [0])
            ->distinct()->pluck('le.routing_line_idx');
        if ($lines->isNotEmpty()) {
            DB::table('routing_line_equipment')->whereIn('routing_line_idx', $lines)->whereNotIn('equipment_idx', $kept ?: [0])->delete();
            foreach ($lines as $lineIdx) {
                foreach (DB::table('routing_line_equipment')->where('routing_line_idx', $lineIdx)->orderBy('priority')->pluck('line_equipment_idx') as $k => $id) {
                    DB::table('routing_line_equipment')->where('line_equipment_idx', $id)->update(['priority' => $k + 1]);
                }
            }
        }
    }

    // 후보에서 빼려는 설비를 지정해 둔 공정 줄 ( 저장 전 안내 · 11-30 ) — 품목 수 · 줄 수
    public function equipUsage(Request $request) {
        $v = $request->validate(['process_idx' => 'required|integer', 'equipment_idxs' => 'required|array|max:100', 'equipment_idxs.*' => 'integer']);
        $rows = DB::table('routing_line_equipment as le')->join('routing_line as rl', 'rl.routing_line_idx', '=', 'le.routing_line_idx')
            ->join('routing as r', 'r.routing_idx', '=', 'rl.routing_idx')
            ->where('rl.process_idx', $v['process_idx'])->whereIn('le.equipment_idx', $v['equipment_idxs'])
            ->get(['le.routing_line_idx', 'r.owner_type', 'r.item_idx', 'r.routing_idx']);
        return response()->json([
            'lines'     => $rows->pluck('routing_line_idx')->unique()->count(),
            'items'     => $rows->where('owner_type', \MesCore\Config\Models\Routing::OWNER_ITEM)->pluck('item_idx')->unique()->count(),
            'routings'  => $rows->pluck('routing_idx')->unique()->count(),
        ]);
    }

    private function toPayload(Process $process): array {
        $data = $process->only([
            'process_idx', 'process_code', 'process_name', 'process_type', 'class_code',
            'inspection_kind', 'insp_first', 'insp_middle', 'insp_last', 'is_system', 'system_key', 'is_use', 'remark', 'default_partner_idx',
        ]);
        $data['default_partner_name'] = $process->defaultPartner?->partner_name;

        $data['equipments'] = $process->equipments->map(fn ($pe) => [
            'process_equipment_idx' => $pe->process_equipment_idx,
            'equipment_idx'         => $pe->equipment_idx,
            'equipment_code'        => $pe->equipment?->equipment_code,
            'equipment_name'        => $pe->equipment?->equipment_name,
            'equipment_is_use'      => $pe->equipment?->is_use,
            'is_default'            => $pe->is_default,
            'setup_loss'            => $pe->setup_loss,
        ])->values();

        return $data;
    }
}
