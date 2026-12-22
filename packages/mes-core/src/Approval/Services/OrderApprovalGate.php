<?php

namespace MesCore\Approval\Services;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * 발주 · 수주 결재 규칙 ( 12-21 · 전자결재 2b · A안 — 결재 승인 = 확정 )
 *   결재를 쓰면( ApprovalService::required ) :
 *     저장   : 확정은 고를 수 없다 → 미확정으로 저장 ( 이미 확정인 건은 그대로 ) · 결재 중에는 고칠 수 없다
 *     요청   : 미확정 + ( 요청 전 · 반려 ) → 결재 문서 · 승인되면 ApprovalTarget 이 확정으로
 *     고침   : 승인받아 확정된 건의 거래처 · 품목 · 수량 · 단가가 바뀌면 미확정으로 돌리고 결재를 다시 ( 경고 )
 *     닫기   : 삭제 · 취소 · 마감하면 결재 중인 문서도 닫는다( 회수 )
 *     다시 열기 : 승인받지 않은 건은 확정이 아니라 미확정으로 연다
 *   결재를 쓰지 않으면 지금 그대로 ( 처리할 때의 설정 — 결재 중이던 건도 막지 않는다 )
 *   모델 : status · approval_status · approval_doc_idx · partner_idx · lines( item_idx · qty · unit_price )
 */
class OrderApprovalGate {

    public function __construct(private ApprovalService $approvals) {}

    public function required(string $type): bool {
        return $this->approvals->required($type);
    }

    /** 저장할 상태 ( 저장 전에 — 결재 중이면 막는다 ) */
    public function statusOnSave(string $type, Model $order, ?string $wanted): ?string {
        if (!$this->required($type)) {
            return $wanted;
        }
        if ($order->exists && $order->approval_status === 'PENDING') {
            throw ValidationException::withMessages(['status' => ['결재 중에는 고칠 수 없습니다. 회수하거나 결재가 끝난 뒤에 고치세요.']]);
        }
        if ($wanted === 'CONFIRMED' && !($order->exists && $order->status === 'CONFIRMED')) {
            return 'DRAFT';   // 확정은 결재 승인으로만
        }
        return $wanted;
    }

    /** 결재에 걸리는 내용 — 거래처 · 품목 · 수량 · 단가 */
    public function signature(Model $order): string {
        $lines = $order->lines()->get(['item_idx', 'qty', 'unit_price'])
            ->map(fn ($l) => (int) $l->item_idx . ':' . (float) $l->qty . ':' . (float) $l->unit_price)->sort()->implode(',');
        return (int) $order->partner_idx . '|' . $lines;
    }

    /** 저장 뒤 ( 트랜잭션 안 ) @return ?string 경고 */
    public function afterSave(string $type, Model $order, ?string $before, string $noun): ?string {
        if (!$this->required($type)) {
            return null;
        }
        if ($order->status === 'DRAFT' && $order->approval_status === 'APPROVED') {
            $order->forceFill(['approval_status' => 'NONE'])->save();   // 손으로 미확정으로 내렸다 → 다시 결재
            return null;
        }
        if ($before !== null && $order->status === 'CONFIRMED' && $order->approval_status === 'APPROVED' && $this->signature($order) !== $before) {
            $order->forceFill(['status' => 'DRAFT', 'approval_status' => 'NONE'])->save();
            return "승인받은 {$noun}의 거래처 · 품목 · 수량 · 단가가 바뀌어 미확정으로 돌렸습니다. 결재를 다시 받아야 확정됩니다.";
        }
        return null;
    }

    /** 결재 요청 ( 상신 ) */
    public function request(string $type, Model $order, ?string $comment): void {
        DB::transaction(function () use ($type, $order, $comment) {
            $o = $order::query()->whereKey($order->getKey())->lockForUpdate()->firstOrFail();
            if (!$this->required($type)) {
                throw ValidationException::withMessages(['status' => [ApprovalService::typeName($type) . ' 결재를 쓰지 않는 설정입니다.']]);
            }
            if ($o->status !== 'DRAFT') {
                throw ValidationException::withMessages(['status' => ['미확정 건만 결재를 요청할 수 있습니다.']]);
            }
            if (!in_array($o->approval_status, ['NONE', 'REJECTED'], true)) {
                throw ValidationException::withMessages(['status' => ['이미 결재 요청했거나 승인된 건입니다.']]);
            }
            $r = $this->approvals->submit($type, (int) $o->getKey(), $comment);
            $o->forceFill([
                'approval_status'  => $r['status'] === 'APPROVED' ? 'APPROVED' : 'PENDING',
                'approval_doc_idx' => $r['doc_idx'],
                'status'           => $r['status'] === 'APPROVED' ? 'CONFIRMED' : $o->status,   // 결재 단계가 없으면( 참조만 ) 바로 확정
            ])->save();
        });
        $order->refresh();
    }

    /** 회수 ( 올린 사람 ) */
    public function recall(Model $order): void {
        if ($order->approval_status !== 'PENDING' || !$order->approval_doc_idx) {
            throw ValidationException::withMessages(['status' => ['결재 중인 건이 아닙니다.']]);
        }
        $this->approvals->recall((int) $order->approval_doc_idx);
        $order->refresh();
    }

    /** 삭제 · 취소 · 마감할 때 — 결재 중이면 닫는다 ( 트랜잭션 안 ) */
    public function close(string $type, Model $order): void {
        if ($order->approval_status === 'PENDING') {
            $this->approvals->cancelFor($type, (int) $order->getKey());
            $order->forceFill(['approval_status' => 'NONE'])->save();
        }
    }

    /** 다시 열기 — 결재를 쓰는데 승인받지 않은 건은 미확정으로 */
    public function reopenStatus(string $type, Model $order): string {
        return $this->required($type) && $order->approval_status !== 'APPROVED' ? 'DRAFT' : 'CONFIRMED';
    }

    /** 화면용 — 결재 진행 ( 결재를 쓰고 결재 문서가 있을 때 ) */
    public function progress(string $type, Model $order): ?array {
        return $order->approval_doc_idx && $this->required($type) ? $this->approvals->progress((int) $order->approval_doc_idx) : null;
    }
}
