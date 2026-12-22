<?php

namespace MesCore\Approval\Services;

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use MesCore\Auth\Models\User;
use MesCore\Basic\Services\PolicyService;
use MesCore\Menu\Services\MenuPermissionService;
use MesCore\Menu\Services\ModuleService;
use MesCore\Support\NotificationService;

/**
 * 전자결재 본체 ( 12-21 · Phase 2a — docs/전자결재-설계.md )
 *
 *   켜고 끄기 : required( 종류 ) = 모듈 「Approval」 켜짐 그리고 그 문서 설정( approval.* ) 켜짐 — 업무 코드 · 화면은 이것만 본다
 *               처리할 때의 설정으로 판단 ( 꺼지면 결재 중이어도 막지 않는다 · 상태 · 이력은 남김 )
 *   결재선    : 전결 규정( 문서 종류 + 금액 구간 · 우선순위 ) → 맞는 결재선 · 없으면 그 종류의 기본 결재선 · 그것도 없으면 상신 못 함
 *   상신      : 결재선의 단계 · 결재자를 approval_stage · approval_action 에 복사 ( 뒤에 결재선을 고쳐도 상신한 문서는 그대로 )
 *               재상신 = 같은 문서의 round + 1 ( 앞 회차 이력은 남는다 )
 *   진행      : 단계를 차례로 연다 — 결재 · 합의는 ALL( 전원 ) / ANY( 한 명 · 나머지 건너뜀 ) · 참조는 알림만 하고 바로 지나간다
 *               한 명이라도 반려하면 문서 전체 반려 · 전결( 권한자 )이면 남은 단계를 건너뛰고 승인
 *   결과      : 승인 · 반려 · 회수가 나면 원본( ApprovalTarget::onResult )에 알린다
 *   알림      : 그 단계 결재자에게 요청 · 참조자에게 참조 · 상신자에게 승인 / 반려 ( 커밋 뒤 )
 */
class ApprovalService {

    public const MODULE   = 'Approval';
    public const BOX_PAGE = 'Approval/ApprovalBox';

    // 문서 종류 — name 이름 · policy 문서별 설정 · page 원본 화면 · notify 알림 종류 앞말( 받기 설정이 업무별 ) · target 원본 연결
    //   발주 · 수주 ( 12-21 · 2b · A안 — 승인 = 확정 · OrderApprovalGate ) · 작업지시 · 외주발주는 결재하지 않는다 ( 12-22 사용자 결정 )
    public const DOC_TYPES = [
        'PURCHASE_ORDER' => ['name' => '발주', 'policy' => 'approval.purchase_order', 'page' => 'Purchase/PurchaseOrderManage', 'notify' => 'PO',
                             'target' => \MesCore\Purchase\Services\PurchaseOrderApproval::class],
        'SALES_ORDER'    => ['name' => '수주', 'policy' => 'approval.sales_order', 'page' => 'Order/SalesOrderManage', 'notify' => 'SO',
                             'target' => \MesCore\Order\Services\SalesOrderApproval::class],
        'SHIPMENT'       => ['name' => '출하', 'policy' => 'approval.shipment', 'page' => 'Shipment/ShipmentManage', 'notify' => 'SHIP',
                             'target' => \MesCore\Shipment\Services\ShipmentApproval::class],
    ];

    public const STEP_TYPES      = ['APPROVAL' => '결재', 'AGREEMENT' => '합의', 'REFERENCE' => '참조'];
    public const PARALLEL_RULES  = ['ALL' => '전원', 'ANY' => '한 명'];
    public const DOC_STATUSES    = ['PENDING' => '결재 중', 'APPROVED' => '승인', 'REJECTED' => '반려', 'CANCELED' => '회수'];
    // 원본 상태 ( 12-22 · 결재함 표시 ) — 결재 기록은 그대로 두고, 그 뒤 원본에 생긴 일만 알린다 · 마감 · 완료는 정상 흐름이라 없음
    public const ORIGIN_STATES   = ['DELETED' => '원본 삭제됨', 'CANCELED' => '원본 취소됨', 'CHANGED' => '승인 뒤 변경됨'];
    public const ACTION_STATUSES = ['WAITING' => '대기', 'APPROVED' => '승인', 'AGREED' => '합의', 'REJECTED' => '반려', 'SKIPPED' => '건너뜀', 'NOTIFIED' => '참조'];

    public function __construct(private PolicyService $policy, private ModuleService $modules) {}

    // ---- 켜고 끄기 ----

    public function on(): bool {
        return $this->modules->isOn(self::MODULE);
    }

    public function required(string $type): bool {
        $def = self::DOC_TYPES[$type] ?? null;
        return $def !== null && $this->on() && (bool) $this->policy->get($def['policy']);
    }

    /** 결재 진행 중 건수 ( 모듈을 끌 때 경고 ) */
    public function pendingCount(): int {
        return DB::table('approval_doc')->where('status', 'PENDING')->count();
    }

    public static function typeName(string $type): string {
        return self::DOC_TYPES[$type]['name'] ?? $type;
    }

    /**
     * 원본 상태 ( 12-22 ) — 문서마다 원본을 지금 확인한다 ( 표 칸 없음 · 볼 때마다 )
     *   없음 → 삭제됨 · 원본 취소 → 취소됨 · 승인한 문서인데 원본이 이 문서로 승인 상태가 아님( 고쳐서 미확정 · 요청 전 ) → 승인 뒤 변경됨
     * @param iterable<object> $docs approval_doc 행 ( approval_doc_idx · doc_type · ref_idx · status )
     * @return array<int, ?string> 문서 idx → ORIGIN_STATES 키 또는 null
     */
    public function originStates(iterable $docs): array {
        $docs = collect($docs);
        $out  = [];
        foreach ($docs->groupBy('doc_type') as $type => $group) {
            $def = self::DOC_TYPES[$type] ?? null;
            $now = $def ? app($def['target'])->currentStates($group->pluck('ref_idx')->map(fn ($v) => (int) $v)->unique()->values()->all()) : [];
            foreach ($group as $d) {
                $o = $now[(int) $d->ref_idx] ?? null;
                $out[(int) $d->approval_doc_idx] = match (true) {
                    !$def                         => null,
                    $o === null                   => 'DELETED',
                    $o['status'] === 'CANCELED'   => 'CANCELED',
                    $d->status === 'APPROVED' && $o['approval_doc_idx'] === (int) $d->approval_doc_idx && $o['approval_status'] !== 'APPROVED' => 'CHANGED',
                    default                       => null,
                };
            }
        }
        return $out;
    }

    // ---- 결재선 고르기 ----

    /** @return array{0:int, 1:?int} [결재선, 맞은 전결 규정] */
    public function pickLine(string $type, ?float $amount): array {
        $rules = DB::table('approval_rule as r')
            ->join('approval_line as l', 'l.approval_line_idx', '=', 'r.approval_line_idx')
            ->where('r.doc_type', $type)->where('r.is_use', 'Y')->where('l.is_use', 'Y')
            ->orderBy('r.priority')->orderBy('r.approval_rule_idx')
            ->get(['r.approval_rule_idx', 'r.approval_line_idx', 'r.amount_min', 'r.amount_max']);
        foreach ($rules as $r) {
            if ($r->amount_min !== null || $r->amount_max !== null) {
                if ($amount === null) continue;   // 금액 구간 규칙은 금액이 있는 문서만
                if ($r->amount_min !== null && $amount < (float) $r->amount_min) continue;
                if ($r->amount_max !== null && $amount > (float) $r->amount_max) continue;
            }
            return [(int) $r->approval_line_idx, (int) $r->approval_rule_idx];
        }
        $default = DB::table('approval_line')->where('doc_type', $type)->where('is_use', 'Y')->where('is_default', 'Y')->value('approval_line_idx');
        if (!$default) {
            throw ValidationException::withMessages(['approval' => [self::typeName($type) . ' 결재선이 없습니다. 전자결재 > 결재선 관리에서 기본 결재선을 먼저 등록하세요.']]);
        }
        return [(int) $default, null];
    }

    // ---- 상신 ----

    /**
     * 상신 · 재상신 — 부르는 쪽 트랜잭션 안에서 ( 원본 상태는 부르는 쪽이 바꾼다 )
     * @return array{doc_idx:int, status:string} status = PENDING · 결재 단계가 없으면( 참조만 ) APPROVED
     */
    public function submit(string $type, int $refIdx, ?string $comment = null): array {
        $def = self::DOC_TYPES[$type] ?? throw new \InvalidArgumentException("알 수 없는 결재 문서 종류 : {$type}");
        $meta = app($def['target'])->meta($refIdx);
        $amount = $meta['amount'] ?? null;
        [$lineIdx, $ruleIdx] = $this->pickLine($type, $amount === null ? null : (float) $amount);

        $stages  = DB::table('approval_line_stage')->where('approval_line_idx', $lineIdx)->orderBy('seq')->get();
        $members = DB::table('approval_line_member')->where('approval_line_idx', $lineIdx)->get()->groupBy('seq');
        if ($stages->isEmpty() || $stages->contains(fn ($s) => !isset($members[$s->seq]))) {
            throw ValidationException::withMessages(['approval' => ['결재선에 결재자가 없는 단계가 있습니다. 결재선 관리에서 고치세요.']]);
        }
        $ids    = $members->flatten()->pluck('account_idx')->map(fn ($x) => (int) $x)->unique();
        $active = User::pickable()->whereIn('account_idx', $ids)->pluck('account_idx')->map(fn ($x) => (int) $x);
        if ($ids->diff($active)->isNotEmpty()) {
            $names = User::whereIn('account_idx', $ids->diff($active))->pluck('user_name')->implode(', ');
            throw ValidationException::withMessages(['approval' => ["결재선에 사용하지 않는 계정이 있습니다 ( {$names} ). 결재선 관리에서 고치세요."]]);
        }

        $doc = DB::table('approval_doc')->where('doc_type', $type)->where('ref_idx', $refIdx)->lockForUpdate()->first();
        if ($doc && $doc->status === 'PENDING') {
            throw ValidationException::withMessages(['approval' => ['이미 결재 중입니다.']]);
        }
        $round = $doc ? (int) $doc->round + 1 : 1;
        $row = [
            'doc_no' => mb_substr($meta['doc_no'], 0, 30), 'title' => mb_substr($meta['title'], 0, 120),
            'body'   => json_encode(['fields' => $meta['fields'] ?? [], 'lines' => $meta['lines'] ?? [], 'line_cols' => $meta['line_cols'] ?? []], JSON_UNESCAPED_UNICODE),
            'amount' => $amount, 'approval_line_idx' => $lineIdx, 'approval_rule_idx' => $ruleIdx,
            'round'  => $round, 'current_seq' => null, 'status' => 'PENDING',
            'draft_comment' => $comment !== null && trim($comment) !== '' ? mb_substr(trim($comment), 0, 500) : null,
            'drafted_by' => (int) Auth::id(), 'drafted_at' => now(), 'final_by' => null, 'closed_at' => null, 'reject_reason' => null,
        ];
        if ($doc) {
            DB::table('approval_doc')->where('approval_doc_idx', $doc->approval_doc_idx)->update($row);
            $docIdx = (int) $doc->approval_doc_idx;
        } else {
            $docIdx = (int) DB::table('approval_doc')->insertGetId($row + ['doc_type' => $type, 'ref_idx' => $refIdx]);
        }

        foreach ($stages as $s) {
            DB::table('approval_stage')->insert(['approval_doc_idx' => $docIdx, 'round' => $round, 'seq' => $s->seq,
                'step_type' => $s->step_type, 'parallel_rule' => $s->parallel_rule, 'status' => 'WAITING']);
            foreach ($members[$s->seq] as $m) {
                DB::table('approval_action')->insert(['approval_doc_idx' => $docIdx, 'round' => $round, 'seq' => $s->seq,
                    'account_idx' => $m->account_idx, 'can_final' => $m->can_final, 'status' => 'WAITING']);
            }
        }

        return ['doc_idx' => $docIdx, 'status' => $this->openNext($docIdx, $round, 0)];
    }

    // 다음 단계를 연다 — 참조는 알리고 지나간다 · 남은 단계가 없으면 승인 @return 문서 상태
    private function openNext(int $docIdx, int $round, int $afterSeq): string {
        $doc    = DB::table('approval_doc')->where('approval_doc_idx', $docIdx)->first();
        $stages = DB::table('approval_stage')->where('approval_doc_idx', $docIdx)->where('round', $round)->where('seq', '>', $afterSeq)->orderBy('seq')->get();
        foreach ($stages as $s) {
            $who = DB::table('approval_action')->where('approval_doc_idx', $docIdx)->where('round', $round)->where('seq', $s->seq)->pluck('account_idx')->all();
            if ($s->step_type === 'REFERENCE') {
                DB::table('approval_action')->where('approval_doc_idx', $docIdx)->where('round', $round)->where('seq', $s->seq)->update(['status' => 'NOTIFIED', 'acted_at' => now()]);
                $this->stageStatus($docIdx, $round, $s->seq, 'DONE');
                $this->notify($doc, 'REFERENCE', $who, '결재 참조', "{$this->drafterName($doc)} 님이 올린 결재를 참조로 받았습니다.");
                continue;
            }
            DB::table('approval_doc')->where('approval_doc_idx', $docIdx)->update(['current_seq' => $s->seq]);
            $this->notify($doc, 'REQUEST', $who, '결재 요청', "{$this->drafterName($doc)} 님이 " . self::STEP_TYPES[$s->step_type] . '을 요청했습니다.');
            return 'PENDING';
        }
        DB::table('approval_doc')->where('approval_doc_idx', $docIdx)->update(['status' => 'APPROVED', 'current_seq' => null, 'closed_at' => now()]);
        return 'APPROVED';
    }

    // ---- 승인 · 반려 ----

    /** 지금 단계 결재자가 승인( 합의 ) · 반려 — 전결은 권한자만 @return 문서 상태 */
    public function decide(int $docIdx, bool $approve, ?string $comment = null, bool $final = false): string {
        $uid     = (int) Auth::id();
        $comment = $comment !== null && trim($comment) !== '' ? mb_substr(trim($comment), 0, 500) : null;
        if (!$approve && $comment === null) {
            throw ValidationException::withMessages(['comment' => ['반려 사유를 넣으세요.']]);
        }
        return DB::transaction(function () use ($docIdx, $approve, $comment, $final, $uid) {
            $doc = DB::table('approval_doc')->where('approval_doc_idx', $docIdx)->lockForUpdate()->first();
            if (!$doc || $doc->status !== 'PENDING' || $doc->current_seq === null) {
                throw ValidationException::withMessages(['approval' => ['결재 중인 문서가 아닙니다.']]);
            }
            $round = (int) $doc->round;
            $seq   = (int) $doc->current_seq;
            $act   = $this->actions($docIdx, $round)->where('seq', $seq)->where('account_idx', $uid)->first();
            if (!$act || $act->status !== 'WAITING') {
                throw ValidationException::withMessages(['approval' => ['지금 결재할 차례가 아닙니다.']]);
            }
            if ($final && $act->can_final !== 'Y') {
                throw ValidationException::withMessages(['approval' => ['전결 권한이 없습니다.']]);
            }
            $stage = DB::table('approval_stage')->where('approval_doc_idx', $docIdx)->where('round', $round)->where('seq', $seq)->first();
            $mine  = fn () => $this->actions($docIdx, $round)->where('seq', $seq)->where('account_idx', $uid);

            if (!$approve) {
                $mine()->update(['status' => 'REJECTED', 'acted_at' => now(), 'comment' => $comment]);
                $this->actions($docIdx, $round)->where('status', 'WAITING')->update(['status' => 'SKIPPED']);
                $this->stageStatus($docIdx, $round, $seq, 'REJECTED');
                DB::table('approval_stage')->where('approval_doc_idx', $docIdx)->where('round', $round)->where('status', 'WAITING')->update(['status' => 'SKIPPED']);
                DB::table('approval_doc')->where('approval_doc_idx', $docIdx)->update(['status' => 'REJECTED', 'current_seq' => null, 'closed_at' => now(), 'reject_reason' => $comment]);
                return $this->finish($docIdx, 'REJECTED', "{$this->actorName()} 님이 반려했습니다. 사유 : {$comment}");
            }

            $mine()->update(['status' => $stage->step_type === 'AGREEMENT' ? 'AGREED' : 'APPROVED', 'is_final' => $final ? 'Y' : 'N', 'acted_at' => now(), 'comment' => $comment]);
            if ($final) {
                // 전결 : 남은 단계 · 결재자 모두 건너뜀 → 승인
                $this->actions($docIdx, $round)->where('status', 'WAITING')->update(['status' => 'SKIPPED']);
                $this->stageStatus($docIdx, $round, $seq, 'DONE');
                DB::table('approval_stage')->where('approval_doc_idx', $docIdx)->where('round', $round)->where('status', 'WAITING')->update(['status' => 'SKIPPED']);
                DB::table('approval_doc')->where('approval_doc_idx', $docIdx)->update(['status' => 'APPROVED', 'current_seq' => null, 'closed_at' => now(), 'final_by' => $uid]);
                return $this->finish($docIdx, 'APPROVED', "{$this->actorName()} 님이 전결로 승인했습니다.");
            }

            $left = $this->actions($docIdx, $round)->where('seq', $seq)->where('status', 'WAITING');
            if ($stage->parallel_rule === 'ANY') {
                $left->update(['status' => 'SKIPPED']);
            } elseif ($left->exists()) {
                return 'PENDING';   // 같은 단계의 다른 결재자를 기다린다
            }
            $this->stageStatus($docIdx, $round, $seq, 'DONE');
            $status = $this->openNext($docIdx, $round, $seq);
            return $status === 'APPROVED' ? $this->finish($docIdx, 'APPROVED', "{$this->actorName()} 님의 승인으로 결재가 끝났습니다.") : $status;
        });
    }

    // ---- 회수 · 원본 취소 ----

    /** 상신자가 결재 중인 문서를 회수 — 원본은 결재 요청 전으로 */
    public function recall(int $docIdx): void {
        DB::transaction(function () use ($docIdx) {
            $doc = DB::table('approval_doc')->where('approval_doc_idx', $docIdx)->lockForUpdate()->first();
            if (!$doc || $doc->status !== 'PENDING') {
                throw ValidationException::withMessages(['approval' => ['결재 중인 문서만 회수할 수 있습니다.']]);
            }
            if ((int) $doc->drafted_by !== (int) Auth::id()) {
                throw ValidationException::withMessages(['approval' => ['올린 사람만 회수할 수 있습니다.']]);
            }
            $this->close($doc);
            app(self::DOC_TYPES[$doc->doc_type]['target'])->onResult((int) $doc->ref_idx, DB::table('approval_doc')->where('approval_doc_idx', $docIdx)->first());
        });
    }

    /** 원본을 취소 · 삭제할 때 — 결재 중이면 회수로 닫는다 ( 원본은 부르는 쪽이 바꾼다 · 부르는 쪽 트랜잭션 안 ) */
    public function cancelFor(string $type, int $refIdx): void {
        $doc = DB::table('approval_doc')->where('doc_type', $type)->where('ref_idx', $refIdx)->lockForUpdate()->first();
        if ($doc && $doc->status === 'PENDING') {
            $this->close($doc);
        }
    }

    private function close(object $doc): void {
        $this->actions((int) $doc->approval_doc_idx, (int) $doc->round)->where('status', 'WAITING')->update(['status' => 'SKIPPED']);
        DB::table('approval_stage')->where('approval_doc_idx', $doc->approval_doc_idx)->where('round', $doc->round)->where('status', 'WAITING')->update(['status' => 'SKIPPED']);
        DB::table('approval_doc')->where('approval_doc_idx', $doc->approval_doc_idx)->update(['status' => 'CANCELED', 'current_seq' => null, 'closed_at' => now()]);
    }

    // 결과를 원본에 알리고 상신자에게 알림
    private function finish(int $docIdx, string $status, string $body): string {
        $doc = DB::table('approval_doc')->where('approval_doc_idx', $docIdx)->first();
        app(self::DOC_TYPES[$doc->doc_type]['target'])->onResult((int) $doc->ref_idx, $doc);
        $this->notify($doc, $status, [(int) $doc->drafted_by], $status === 'APPROVED' ? '결재 승인' : '결재 반려', $body);
        return $status;
    }

    // ---- 보기 ----

    /** 진행 — 회차별 단계 · 결재자 + 내가 할 수 있는 것 ( 결재함 상세 · 원본 화면 ) */
    public function progress(int $docIdx): ?array {
        $doc = DB::table('approval_doc')->where('approval_doc_idx', $docIdx)->first();
        if (!$doc) return null;
        $uid     = (int) Auth::id();
        $stages  = DB::table('approval_stage')->where('approval_doc_idx', $docIdx)->orderBy('round')->orderBy('seq')->get();
        $actions = DB::table('approval_action')->where('approval_doc_idx', $docIdx)->orderBy('round')->orderBy('seq')->orderBy('account_idx')->get();
        $names   = User::namesFor($actions->pluck('account_idx')->push($doc->drafted_by)->push($doc->final_by));
        $mine    = $doc->status === 'PENDING'
            ? $actions->first(fn ($a) => (int) $a->round === (int) $doc->round && (int) $a->seq === (int) $doc->current_seq && (int) $a->account_idx === $uid && $a->status === 'WAITING')
            : null;
        $rounds = $stages->groupBy('round')->map(fn ($ss, $round) => [
            'round'  => (int) $round,
            'stages' => $ss->map(fn ($s) => [
                'seq' => (int) $s->seq, 'step_type' => $s->step_type, 'step_name' => self::STEP_TYPES[$s->step_type],
                'parallel_rule' => $s->parallel_rule, 'status' => $s->status,
                'current' => $doc->status === 'PENDING' && (int) $round === (int) $doc->round && (int) $s->seq === (int) $doc->current_seq,
                'members' => $actions->filter(fn ($a) => (int) $a->round === (int) $round && (int) $a->seq === (int) $s->seq)->map(fn ($a) => [
                    'account_idx' => (int) $a->account_idx, 'name' => $names[$a->account_idx] ?? '( 없는 계정 )',
                    'status' => $a->status, 'status_name' => self::ACTION_STATUSES[$a->status], 'is_final' => $a->is_final === 'Y',
                    'acted_at' => $a->acted_at ? substr((string) $a->acted_at, 0, 16) : null, 'comment' => $a->comment,
                ])->values()->all(),
            ])->values()->all(),
        ])->values()->all();

        return [
            'approval_doc_idx' => (int) $doc->approval_doc_idx,
            'doc_type'    => $doc->doc_type,
            'type_name'   => self::typeName($doc->doc_type),
            'ref_idx'     => (int) $doc->ref_idx,
            'doc_no'      => $doc->doc_no,
            'title'       => $doc->title,
            'body'        => json_decode((string) $doc->body, true) ?: ['fields' => [], 'lines' => [], 'line_cols' => []],
            'amount'      => $doc->amount === null ? null : (float) $doc->amount,
            'round'       => (int) $doc->round,
            'status'      => $doc->status,
            'status_name' => self::DOC_STATUSES[$doc->status],
            'draft_comment' => $doc->draft_comment,
            'drafted_by'  => (int) $doc->drafted_by,
            'drafter'     => $names[$doc->drafted_by] ?? '',
            'drafted_at'  => substr((string) $doc->drafted_at, 0, 16),
            'closed_at'   => $doc->closed_at ? substr((string) $doc->closed_at, 0, 16) : null,
            'final_by'    => $doc->final_by ? ($names[$doc->final_by] ?? '') : null,
            'reject_reason' => $doc->reject_reason,
            'rounds'      => $rounds,
            'can_act'     => (bool) $mine,
            'can_final'   => $mine && $mine->can_final === 'Y',
            'act_type'    => $mine ? DB::table('approval_stage')->where('approval_doc_idx', $docIdx)->where('round', $doc->round)->where('seq', $doc->current_seq)->value('step_type') : null,
            'can_recall'  => $doc->status === 'PENDING' && (int) $doc->drafted_by === $uid,
        ];
    }

    /** 이 문서를 볼 수 있나 — 상신자 · 결재선에 든 사람 · 시스템 계정 */
    public function canView(int $docIdx): bool {
        $u = Auth::user();
        if (!$u) return false;
        if ((int) $u->user_level === User::SYSTEM_LEVEL) return true;
        return DB::table('approval_doc')->where('approval_doc_idx', $docIdx)->where('drafted_by', $u->account_idx)->exists()
            || DB::table('approval_action')->where('approval_doc_idx', $docIdx)->where('account_idx', $u->account_idx)->exists();
    }

    /** 이 사람이 결재함을 열 수 있나 ( 결재선 관리 — 권한이 없는 결재자 경고 ) */
    public static function canOpenBox(User $u): bool {
        return app(MenuPermissionService::class)->canPage($u, self::BOX_PAGE, 'can_read');
    }

    // ---- 내부 ----

    private function actions(int $docIdx, int $round) {
        return DB::table('approval_action')->where('approval_doc_idx', $docIdx)->where('round', $round);
    }

    private function stageStatus(int $docIdx, int $round, int $seq, string $status): void {
        DB::table('approval_stage')->where('approval_doc_idx', $docIdx)->where('round', $round)->where('seq', $seq)->update(['status' => $status]);
    }

    // 알림 ( 커밋 뒤 ) — 종류 = 업무 앞말 + _APPROVAL_ + 사건 · 요청 · 참조는 결재함으로 · 결과는 원본 화면으로
    private function notify(object $doc, string $event, array $to, string $title, string $body): void {
        $def  = self::DOC_TYPES[$doc->doc_type];
        $kind = "{$def['notify']}_APPROVAL_{$event}";
        $msg  = [
            'title' => "{$def['name']} {$title} · {$doc->doc_no}", 'body' => $body,
            'page' => in_array($event, ['REQUEST', 'REFERENCE'], true) ? self::BOX_PAGE : $def['page'],
            'keyword' => $doc->doc_no, 'ref_type' => 'approval_doc', 'ref_idx' => (int) $doc->approval_doc_idx,
        ];
        DB::afterCommit(fn () => app(NotificationService::class)->send($kind, $to, $msg));
    }

    private function drafterName(object $doc): string {
        return (string) (User::whereKey($doc->drafted_by)->value('user_name') ?? '');
    }

    private function actorName(): string {
        $u = Auth::user();
        return $u ? ($u->user_name ?: $u->user_id) : '';
    }
}
