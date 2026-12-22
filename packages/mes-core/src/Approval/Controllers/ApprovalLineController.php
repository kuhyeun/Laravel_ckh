<?php

namespace MesCore\Approval\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use MesCore\Approval\Services\ApprovalService;
use MesCore\Auth\Models\User;
use MesCore\Http\Controller;

/**
 * 결재선 관리 ( Approval/ApprovalLineManage · 12-21 ) — docs/전자결재-설계.md §3 · §6-1
 *   결재선 : 문서 종류 · 이름 · 기본( 종류마다 하나 ) · 사용 + 단계( 결재 · 합의 · 참조 / 전원 · 한 명 ) + 단계별 결재자( 전결 권한 )
 *            결재 · 합의 단계가 하나는 있어야 한다 · 고쳐도 이미 상신한 문서는 그대로 ( 상신할 때 복사 )
 *            상신에 쓰였거나 전결 규정이 가리키면 지울 수 없다 → 사용 끄기
 *   전결 규정 : 문서 종류 + 금액 구간( 이상 ~ 이하 · 비우면 없음 ) → 결재선 · 순서( 위부터 먼저 ) — 안 맞으면 기본 결재선
 *   결재함 권한 : 결재자가 결재함을 열 수 없으면 경고 ( 막지 않음 — 권한은 사용자 · 템플릿에서 준다 )
 */
class ApprovalLineController extends Controller {

    public function formData() {
        $users = User::pickable()->orderBy('user_name')->get(['account_idx', 'user_id', 'user_name', 'user_level', 'permission_template_idx']);
        return response()->json([
            'doc_types'      => collect(ApprovalService::DOC_TYPES)->map(fn ($d, $k) => ['value' => $k, 'label' => $d['name']])->values(),
            'step_types'     => collect(ApprovalService::STEP_TYPES)->map(fn ($n, $k) => ['value' => $k, 'label' => $n])->values(),
            'parallel_rules' => collect(ApprovalService::PARALLEL_RULES)->map(fn ($n, $k) => ['value' => $k, 'label' => $n])->values(),
            'users'          => $users->map(fn (User $u) => ['account_idx' => (int) $u->account_idx, 'user_id' => $u->user_id, 'user_name' => $u->user_name,
                                    'box' => ApprovalService::canOpenBox($u)])->values(),
            'doc_settings'   => collect(ApprovalService::DOC_TYPES)->map(fn ($d, $k) => app(ApprovalService::class)->required($k))->all(),
        ]);
    }

    // ---- 결재선 ----

    public function lines() {
        $lines   = DB::table('approval_line')->orderBy('doc_type')->orderByDesc('is_default')->orderBy('line_name')->get();
        $stages  = DB::table('approval_line_stage')->orderBy('seq')->get()->groupBy('approval_line_idx');
        $members = DB::table('approval_line_member')->orderBy('seq')->get()->groupBy(fn ($m) => "{$m->approval_line_idx}-{$m->seq}");
        $names   = User::namesFor(DB::table('approval_line_member')->pluck('account_idx'));
        $used    = DB::table('approval_doc')->groupBy('approval_line_idx')->selectRaw('approval_line_idx, COUNT(*) AS n')->pluck('n', 'approval_line_idx');
        $ruled   = DB::table('approval_rule')->groupBy('approval_line_idx')->selectRaw('approval_line_idx, COUNT(*) AS n')->pluck('n', 'approval_line_idx');
        return response()->json(['lines' => $lines->map(fn ($l) => [
            'approval_line_idx' => (int) $l->approval_line_idx,
            'doc_type'   => $l->doc_type,
            'type_name'  => ApprovalService::typeName($l->doc_type),
            'line_name'  => $l->line_name,
            'is_default' => $l->is_default,
            'is_use'     => $l->is_use,
            'used'       => (int) ($used[$l->approval_line_idx] ?? 0),
            'ruled'      => (int) ($ruled[$l->approval_line_idx] ?? 0),
            'stages'     => ($stages[$l->approval_line_idx] ?? collect())->map(fn ($s) => [
                'step_type' => $s->step_type, 'parallel_rule' => $s->parallel_rule,
                'members'   => ($members["{$l->approval_line_idx}-{$s->seq}"] ?? collect())->map(fn ($m) => [
                    'account_idx' => (int) $m->account_idx, 'name' => $names[$m->account_idx] ?? '( 없는 계정 )', 'can_final' => $m->can_final,
                ])->values(),
            ])->values(),
        ])->values()]);
    }

    public function saveLine(Request $request) {
        $v = $request->validate([
            'approval_line_idx'          => 'nullable|integer|exists:approval_line,approval_line_idx',
            'doc_type'                   => ['required', Rule::in(array_keys(ApprovalService::DOC_TYPES))],
            'line_name'                  => 'required|string|max:60',
            'is_default'                 => 'required|in:Y,N',
            'is_use'                     => 'required|in:Y,N',
            'stages'                     => 'required|array|min:1|max:20',
            'stages.*.step_type'         => ['required', Rule::in(array_keys(ApprovalService::STEP_TYPES))],
            'stages.*.parallel_rule'     => 'required|in:ALL,ANY',
            'stages.*.members'           => 'required|array|min:1|max:30',
            'stages.*.members.*.account_idx' => ['required', 'integer', User::pickableRule()],
            'stages.*.members.*.can_final'   => 'required|in:Y,N',
        ], ['stages.*.members.required' => '단계마다 결재자를 한 명 이상 넣으세요.', 'stages.*.members.min' => '단계마다 결재자를 한 명 이상 넣으세요.'], [
            'doc_type' => '문서 종류', 'line_name' => '결재선 이름', 'stages' => '단계', 'stages.*.members.*.account_idx' => '결재자',
        ]);
        if (!collect($v['stages'])->contains(fn ($s) => $s['step_type'] !== 'REFERENCE')) {
            throw ValidationException::withMessages(['stages' => ['결재 또는 합의 단계가 하나는 있어야 합니다.']]);
        }
        foreach ($v['stages'] as $i => $s) {
            $ids = array_column($s['members'], 'account_idx');
            if (count($ids) !== count(array_unique($ids))) {
                throw ValidationException::withMessages(["stages.{$i}.members" => [($i + 1) . '단계에 같은 사람이 두 번 들어 있습니다.']]);
            }
        }
        if ($v['is_default'] === 'Y' && $v['is_use'] !== 'Y') {
            throw ValidationException::withMessages(['is_use' => ['기본 결재선은 사용으로 두어야 합니다.']]);
        }

        $idx = DB::transaction(function () use ($v) {
            $row = ['doc_type' => $v['doc_type'], 'line_name' => $v['line_name'], 'is_default' => $v['is_default'], 'is_use' => $v['is_use']];
            if ($v['approval_line_idx'] ?? null) {
                $idx = (int) $v['approval_line_idx'];
                $old = DB::table('approval_line')->where('approval_line_idx', $idx)->lockForUpdate()->first();
                if ($old->doc_type !== $v['doc_type'] && DB::table('approval_rule')->where('approval_line_idx', $idx)->exists()) {
                    throw ValidationException::withMessages(['doc_type' => ['전결 규정이 가리키는 결재선은 문서 종류를 바꿀 수 없습니다.']]);
                }
                DB::table('approval_line')->where('approval_line_idx', $idx)->update($row + ['update_account_idx' => Auth::id(), 'update_datetime' => now()]);
                DB::table('approval_line_stage')->where('approval_line_idx', $idx)->delete();
                DB::table('approval_line_member')->where('approval_line_idx', $idx)->delete();
            } else {
                $idx = (int) DB::table('approval_line')->insertGetId($row + ['create_account_idx' => Auth::id(), 'create_datetime' => now()]);
            }
            if ($v['is_default'] === 'Y') {
                DB::table('approval_line')->where('doc_type', $v['doc_type'])->where('approval_line_idx', '!=', $idx)->update(['is_default' => 'N']);
            }
            foreach (array_values($v['stages']) as $i => $s) {
                $seq = $i + 1;
                $many = count($s['members']) > 1;
                DB::table('approval_line_stage')->insert(['approval_line_idx' => $idx, 'seq' => $seq, 'step_type' => $s['step_type'], 'parallel_rule' => $many ? $s['parallel_rule'] : 'ALL']);
                foreach ($s['members'] as $m) {
                    DB::table('approval_line_member')->insert(['approval_line_idx' => $idx, 'seq' => $seq, 'account_idx' => (int) $m['account_idx'],
                        'can_final' => $s['step_type'] === 'APPROVAL' ? $m['can_final'] : 'N']);   // 전결은 결재 단계만
                }
            }
            return $idx;
        });
        return response()->json(['message' => 'Success', 'approval_line_idx' => $idx]);
    }

    public function deleteLine(Request $request) {
        $idx = (int) $request->validate(['approval_line_idx' => 'required|integer|exists:approval_line,approval_line_idx'])['approval_line_idx'];
        if (DB::table('approval_rule')->where('approval_line_idx', $idx)->exists()) {
            return response()->json(['message' => '전결 규정이 이 결재선을 가리킵니다. 규정을 먼저 지우거나 바꾸세요.'], 422);
        }
        if (DB::table('approval_doc')->where('approval_line_idx', $idx)->exists()) {
            return response()->json(['message' => '상신에 쓰인 결재선은 지울 수 없습니다. 사용을 끄세요.'], 422);
        }
        DB::transaction(function () use ($idx) {
            DB::table('approval_line_member')->where('approval_line_idx', $idx)->delete();
            DB::table('approval_line_stage')->where('approval_line_idx', $idx)->delete();
            DB::table('approval_line')->where('approval_line_idx', $idx)->delete();
        });
        return response()->json(['message' => 'Success']);
    }

    // ---- 전결 규정 ( 목록 통째로 저장 — 순서 = 위부터 ) ----

    public function rules() {
        return response()->json(['rules' => DB::table('approval_rule')->orderBy('doc_type')->orderBy('priority')->orderBy('approval_rule_idx')->get()
            ->map(fn ($r) => [
                'approval_rule_idx' => (int) $r->approval_rule_idx, 'doc_type' => $r->doc_type,
                'amount_min' => $r->amount_min === null ? '' : (string) (float) $r->amount_min,
                'amount_max' => $r->amount_max === null ? '' : (string) (float) $r->amount_max,
                'approval_line_idx' => (int) $r->approval_line_idx, 'is_use' => $r->is_use,
            ])->values()]);
    }

    public function saveRules(Request $request) {
        $v = $request->validate([
            'rules'                     => 'present|array|max:200',
            'rules.*.approval_rule_idx' => 'nullable|integer',
            'rules.*.doc_type'          => ['required', Rule::in(array_keys(ApprovalService::DOC_TYPES))],
            'rules.*.amount_min'        => 'nullable|numeric|min:0|max:9999999999999999',
            'rules.*.amount_max'        => 'nullable|numeric|min:0|max:9999999999999999',
            'rules.*.approval_line_idx' => 'required|integer|exists:approval_line,approval_line_idx',
            'rules.*.is_use'            => 'required|in:Y,N',
        ], [], ['rules.*.doc_type' => '문서 종류', 'rules.*.amount_min' => '금액 이상', 'rules.*.amount_max' => '금액 이하', 'rules.*.approval_line_idx' => '결재선']);
        $lineTypes = DB::table('approval_line')->pluck('doc_type', 'approval_line_idx');
        foreach ($v['rules'] as $i => $r) {
            if (($lineTypes[$r['approval_line_idx']] ?? null) !== $r['doc_type']) {
                throw ValidationException::withMessages(["rules.{$i}.approval_line_idx" => [($i + 1) . '번째 규정 : 문서 종류가 다른 결재선입니다.']]);
            }
            if (($r['amount_min'] ?? null) !== null && ($r['amount_max'] ?? null) !== null && (float) $r['amount_min'] > (float) $r['amount_max']) {
                throw ValidationException::withMessages(["rules.{$i}.amount_max" => [($i + 1) . '번째 규정 : 금액 이하가 이상보다 작습니다.']]);
            }
        }
        // 목록에서 뺀 규정은 저장할 때 지운다 — 삭제 권한
        $sent = collect($v['rules'])->pluck('approval_rule_idx')->filter()->map(fn ($x) => (int) $x)->all();
        if (DB::table('approval_rule')->whereNotIn('approval_rule_idx', $sent ?: [0])->exists()
            && !app(\MesCore\Menu\Services\MenuPermissionService::class)->canPageForMe('Approval/ApprovalLineManage', 'can_delete')) {
            return response()->json(['message' => '규정을 지우려면 삭제 권한이 있어야 합니다.'], 403);
        }
        DB::transaction(function () use ($v) {
            $keep = [];
            $prio = [];
            foreach ($v['rules'] as $r) {
                $row = [
                    'doc_type' => $r['doc_type'], 'approval_line_idx' => (int) $r['approval_line_idx'], 'is_use' => $r['is_use'],
                    'amount_min' => ($r['amount_min'] ?? null) === null ? null : (float) $r['amount_min'],
                    'amount_max' => ($r['amount_max'] ?? null) === null ? null : (float) $r['amount_max'],
                    'priority'   => $prio[$r['doc_type']] = ($prio[$r['doc_type']] ?? 0) + 1,
                ];
                $id = (int) ($r['approval_rule_idx'] ?? 0);
                if ($id && DB::table('approval_rule')->where('approval_rule_idx', $id)->exists()) {
                    DB::table('approval_rule')->where('approval_rule_idx', $id)->update($row + ['update_account_idx' => Auth::id(), 'update_datetime' => now()]);
                } else {
                    $id = (int) DB::table('approval_rule')->insertGetId($row + ['create_account_idx' => Auth::id(), 'create_datetime' => now()]);
                }
                $keep[] = $id;
            }
            DB::table('approval_rule')->whereNotIn('approval_rule_idx', $keep ?: [0])->delete();
        });
        return $this->rules();
    }
}
