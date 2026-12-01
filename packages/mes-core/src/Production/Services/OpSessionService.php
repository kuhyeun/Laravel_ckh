<?php

namespace MesCore\Production\Services;

use Carbon\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use MesCore\Production\Models\WorkOrderOp;

/**
 * 공정 실적 작업 시작 / 종료 · 유휴 ( 12-01 )
 *   진행 중 작업( work_order_op_session ) : [작업 시작] 으로 생긴다 — 재고 · 실적 · 공정 상태는 그대로 ( 첫 실적이 저장될 때 공정이 시작된다 )
 *     같은 공정 · 같은 설비 · 같은 작업자 진행 중이 있으면 막는다 · 설비 · 작업자가 다르면 여러 개 동시에
 *     종료 · 취소 : 시작한 계정 · 그 작업자 본인 · 관리자( 사용자 레벨 1 이하 )
 *     [작업 종료] = 실적 등록( addRun + session_idx ) — 실적이 생기면 DONE · run_idx
 *   유휴( work_order_op_run_idle ) : 실적 시작 ~ 종료 안 · 서로 겹치지 않게 · 소요 = ( 종료 − 시작 ) − 유휴 합 ( 설정과 관계없이 )
 */
class OpSessionService {

    public const IDLE_GROUP = 'IDLE_REASON';

    public function start(WorkOrderOp $op, array $d): int {
        return DB::transaction(function () use ($op, $d) {
            $op = WorkOrderOp::with('process')->lockForUpdate()->find($op->work_order_op_idx);
            if ($op->status === 'DONE' || DB::table('work_order')->where('work_order_idx', $op->work_order_idx)->value('status') === 'DONE') {
                throw ValidationException::withMessages(['op' => ['완료된 공정은 시작할 수 없습니다.']]);
            }
            if (!$op->isQtyOp() || $op->isSubconOp()) {
                throw ValidationException::withMessages(['op' => ['실적을 쌓는 생산 공정만 시작할 수 있습니다.']]);
            }
            // 실적을 넣을 수 없는 공정( 앞 공정 · 자재 출고 등 )이면 시작도 막는다 — 실적 등록과 같은 조건
            $ops = WorkOrderOp::with('process')->where('work_order_idx', $op->work_order_idx)->orderBy('seq')->get();
            if ($block = app(OpResultService::class)->workBlock($ops, $ops->firstWhere('work_order_op_idx', $op->work_order_op_idx))) {
                throw ValidationException::withMessages(['op' => [$block]]);
            }
            $at = !empty($d['started_at']) ? Carbon::parse($d['started_at']) : now();
            if ($at->gt(now()->addMinutes(10))) throw ValidationException::withMessages(['started_at' => ['아직 오지 않은 시각입니다.']]);
            $dup = DB::table('work_order_op_session')->where('work_order_op_idx', $op->work_order_op_idx)->where('status', 'OPEN')
                ->where('operator_idx', $d['operator_idx'])
                ->where(fn ($q) => empty($d['equipment_idx']) ? $q->whereNull('equipment_idx') : $q->where('equipment_idx', $d['equipment_idx']))
                ->exists();
            if ($dup) throw ValidationException::withMessages(['equipment_idx' => ['같은 작업자 · 같은 설비로 이미 진행 중입니다. 그 작업을 먼저 종료하세요.']]);
            return DB::table('work_order_op_session')->insertGetId([
                'work_order_op_idx' => $op->work_order_op_idx, 'equipment_idx' => ($d['equipment_idx'] ?? null) ?: null, 'operator_idx' => $d['operator_idx'],   // 설비 키가 없어도 ( 12-01 점검 )
                'started_at' => $at, 'status' => 'OPEN', 'create_account_idx' => Auth::id() ?? 0, 'create_datetime' => now(),
            ]);
        });
    }

    /** 종료 · 취소할 수 있는가 — 시작한 계정 · 그 작업자 본인 · 관리자 */
    public function canHandle(object $s): bool {
        $me = Auth::user();
        return $me && ((int) $s->create_account_idx === (int) $me->account_idx || (int) $s->operator_idx === (int) $me->account_idx || (int) ($me->user_level ?? 99) <= 1);
    }

    /** 실적 등록 전에 — 이 공정의 진행 중이고 내가 종료할 수 있는 것 */
    public function openFor(int $sessionIdx, int $opIdx): object {
        $s = DB::table('work_order_op_session')->where('session_idx', $sessionIdx)->first();
        if (!$s || $s->status !== 'OPEN' || (int) $s->work_order_op_idx !== $opIdx) {
            throw ValidationException::withMessages(['session_idx' => ['진행 중인 작업이 아닙니다. 창을 닫고 다시 여세요. ( 이미 종료 · 취소됨 )']]);
        }
        if (!$this->canHandle($s)) abort(403, '이 작업은 시작한 사람 · 그 작업자 · 관리자만 종료할 수 있습니다.');
        return $s;
    }

    public function finish(int $sessionIdx, int $runIdx): void {
        DB::table('work_order_op_session')->where('session_idx', $sessionIdx)->where('status', 'OPEN')
            ->update(['status' => 'DONE', 'run_idx' => $runIdx, 'ended_at' => now(), 'ended_by' => Auth::id(), 'update_account_idx' => Auth::id()]);
    }

    public function cancel(int $sessionIdx): void {
        DB::transaction(function () use ($sessionIdx) {
            $s = DB::table('work_order_op_session')->where('session_idx', $sessionIdx)->lockForUpdate()->first();
            if (!$s || $s->status !== 'OPEN') throw ValidationException::withMessages(['session_idx' => ['진행 중인 작업이 아닙니다.']]);
            if (!$this->canHandle($s)) abort(403, '이 작업은 시작한 사람 · 그 작업자 · 관리자만 취소할 수 있습니다.');
            DB::table('work_order_op_session')->where('session_idx', $sessionIdx)
                ->update(['status' => 'CANCELED', 'ended_at' => now(), 'ended_by' => Auth::id(), 'update_account_idx' => Auth::id()]);
        });
    }

    /** 공정들의 진행 중 작업 { op_idx: [ … ] } */
    public function openByOps(array $opIdxs): array {
        if (!$opIdxs) return [];
        $rows = DB::table('work_order_op_session as s')
            ->leftJoin('equipment as e', 'e.equipment_idx', '=', 's.equipment_idx')
            ->leftJoin('account_member as u', 'u.account_idx', '=', 's.operator_idx')
            ->whereIn('s.work_order_op_idx', $opIdxs)->where('s.status', 'OPEN')->orderBy('s.started_at')
            ->get(['s.*', 'e.equipment_name', 'u.user_name', 'u.user_id']);
        $out = [];
        foreach ($rows as $s) {
            $out[$s->work_order_op_idx][] = [
                'session_idx' => (int) $s->session_idx, 'equipment_idx' => $s->equipment_idx ? (int) $s->equipment_idx : null, 'equipment_name' => $s->equipment_name,
                'operator_idx' => (int) $s->operator_idx, 'operator' => $s->user_name ?: $s->user_id, 'started_at' => substr((string) $s->started_at, 0, 16),
                'mine' => (int) $s->operator_idx === (int) Auth::id() || (int) $s->create_account_idx === (int) Auth::id(),
                'can_handle' => $this->canHandle($s),
            ];
        }
        return $out;
    }

    // ---- 유휴 ----

    /** 실적들의 유휴 합( 분 ) { run_idx: 분 } */
    public function idleMinutes(array $runIdxs): array {
        if (!$runIdxs) return [];
        return DB::table('work_order_op_run_idle')->whereIn('run_idx', $runIdxs)->groupBy('run_idx')
            ->selectRaw('run_idx, SUM(TIMESTAMPDIFF(MINUTE, idle_from, idle_to)) AS m')->pluck('m', 'run_idx')->map(fn ($m) => (int) $m)->all();
    }

    public function idles(int $runIdx): array {
        $names = DB::table('system_code')->where('system_code_group_key', self::IDLE_GROUP)->pluck('system_code_name', 'system_code_key');
        return DB::table('work_order_op_run_idle as i')
            ->leftJoin('account_member as a', 'a.account_idx', '=', DB::raw('COALESCE(i.entered_by, i.create_account_idx)'))
            ->where('i.run_idx', $runIdx)->orderBy('i.idle_from')
            ->get(['i.*', 'a.user_name'])
            ->map(fn ($i) => [
                'idle_idx' => (int) $i->idle_idx, 'idle_from' => substr((string) $i->idle_from, 0, 16), 'idle_to' => substr((string) $i->idle_to, 0, 16),
                'minutes' => (int) round((strtotime($i->idle_to) - strtotime($i->idle_from)) / 60),
                'reason_code' => $i->reason_code, 'reason' => $names[$i->reason_code] ?? $i->reason_code, 'remark' => $i->remark, 'created_by' => $i->user_name,
                'entered_by' => (int) ($i->entered_by ?? $i->create_account_idx),
            ])->all();
    }

    /** 유휴 넣기 · 고치기 ( $idleIdx 있으면 고치기 · 12-01 ) — 작업 시간 안 · 다른 유휴와 겹치지 않게 */
    public function addIdle(int $runIdx, array $d, ?int $idleIdx = null): void {
        DB::transaction(function () use ($runIdx, $d, $idleIdx) {
            $run = DB::table('work_order_op_run')->where('run_idx', $runIdx)->lockForUpdate()->first();
            if (!$run || $run->is_canceled === 'Y') throw ValidationException::withMessages(['run_idx' => ['취소된 실적에는 유휴를 넣을 수 없습니다.']]);
            if (!$run->started_at) throw ValidationException::withMessages(['run_idx' => ['작업 시작 시각이 없는 실적입니다. 작업 시간을 먼저 고치세요.']]);
            $from = Carbon::parse($d['idle_from']); $to = Carbon::parse($d['idle_to']);
            if ($to->lte($from)) throw ValidationException::withMessages(['idle_to' => ['유휴 끝이 유휴 시작보다 늦어야 합니다.']]);
            if ($from->lt(Carbon::parse($run->started_at)) || $to->gt(Carbon::parse($run->worked_at))) {
                throw ValidationException::withMessages(['idle_from' => ['유휴 시간은 작업 시간( ' . substr($run->started_at, 0, 16) . ' ~ ' . substr($run->worked_at, 0, 16) . ' ) 안에 넣으세요.']]);
            }
            $overlap = DB::table('work_order_op_run_idle')->where('run_idx', $runIdx)->where('idle_from', '<', $to)->where('idle_to', '>', $from)
                ->when($idleIdx, fn ($q) => $q->where('idle_idx', '!=', $idleIdx))->exists();
            if ($overlap) throw ValidationException::withMessages(['idle_from' => ['이미 넣은 유휴 시간과 겹칩니다.']]);
            if ($idleIdx) {
                DB::table('work_order_op_run_idle')->where('idle_idx', $idleIdx)->update([
                    'idle_from' => $from, 'idle_to' => $to, 'reason_code' => $d['reason_code'], 'remark' => $d['remark'] ?? null,
                    'entered_by' => $d['entered_by'] ?? Auth::id(),
                    'update_account_idx' => Auth::id(), 'update_datetime' => now(),
                ]);
                return;
            }
            DB::table('work_order_op_run_idle')->insert([
                'run_idx' => $runIdx, 'idle_from' => $from, 'idle_to' => $to, 'reason_code' => $d['reason_code'], 'remark' => $d['remark'] ?? null,
                'entered_by' => $d['entered_by'] ?? Auth::id(),   // 입력자 ( 고른 사람 · 기본 = 로그인 계정 )
                'create_account_idx' => Auth::id() ?? 0, 'create_datetime' => now(),
            ]);
        });
    }

    /** 유휴 지우기 ( 12-01 점검 — 넣기 · 고치기와 같은 막기 : 취소된 실적 ) — 지운 유휴의 run_idx */
    public function deleteIdle(int $idleIdx): int {
        return DB::transaction(function () use ($idleIdx) {
            $idle = DB::table('work_order_op_run_idle')->where('idle_idx', $idleIdx)->lockForUpdate()->first();
            if (!$idle) abort(404, '유휴 기록을 찾을 수 없습니다.');
            $run = DB::table('work_order_op_run')->where('run_idx', $idle->run_idx)->first(['is_canceled']);
            if (!$run || $run->is_canceled === 'Y') throw ValidationException::withMessages(['idle_idx' => ['취소된 실적의 유휴는 지울 수 없습니다.']]);
            DB::table('work_order_op_run_idle')->where('idle_idx', $idleIdx)->delete();
            return (int) $idle->run_idx;
        });
    }

    /** 작업 시간을 고칠 때 — 유휴가 새 시간 밖으로 나가면 막는다 */
    public function assertIdlesWithin(int $runIdx, ?Carbon $startedAt, Carbon $workedAt): void {
        $q = DB::table('work_order_op_run_idle')->where('run_idx', $runIdx);
        if (!(clone $q)->exists()) return;
        if (!$startedAt || (clone $q)->where(fn ($o) => $o->where('idle_from', '<', $startedAt)->orWhere('idle_to', '>', $workedAt))->exists()) {
            throw ValidationException::withMessages(['started_at' => ['넣어 둔 유휴 시간이 새 작업 시간 밖으로 나갑니다. 유휴를 먼저 고치세요.']]);
        }
    }
}
