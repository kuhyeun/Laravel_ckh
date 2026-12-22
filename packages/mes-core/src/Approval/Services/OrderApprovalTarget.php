<?php

namespace MesCore\Approval\Services;

use Illuminate\Database\Eloquent\Model;
use MesCore\Config\Models\Item;

/**
 * 발주 · 수주 ↔ 전자결재 공통 ( 12-21 · 2b · A안 ) — PurchaseOrderApproval · SalesOrderApproval
 *   요약 : 거래처 · 날짜 · 건명 · 품목 수 · 비고 ( + 종류별 칸 ) + 줄( 품목 · 수량 · 단가 · 금액 · 예정일 ) · 금액 = 합계 금액
 *   결과 : 미확정이고 그 결재 문서일 때만 — 승인 → 확정 · 반려 → 반려 표시( 미확정 그대로 ) · 회수 → 요청 전
 */
abstract class OrderApprovalTarget implements ApprovalTarget {
    use \MesCore\Support\FormatsQty;

    /** @return class-string<Model> */
    abstract protected function model(): string;

    /** ['partner' => '구매처', 'date' => '발주일', 'due' => '입고 예정일', 'title' => '발주'] */
    abstract protected function labels(): array;

    /** 종류별로 더 보일 칸 [[항목, 값]] */
    protected function extraFields(Model $o): array {
        return [];
    }

    public function meta(int $refIdx): array {
        $L = $this->labels();
        $o = ($this->model())::with(['partner', 'lines.item'])->findOrFail($refIdx);
        $lines = $o->lines->map(fn ($l) => [
            'item'  => Item::labelOf($l->item),
            'qty'   => $this->num((float) $l->qty) . ($l->item?->spec_unit ? " {$l->item->spec_unit}" : ''),
            'price' => number_format((float) $l->unit_price),
            'sum'   => number_format((float) $l->amount),
            'due'   => (string) $l->due_date?->toDateString(),
        ])->values()->all();
        $partner = $o->partner?->partner_name ?? '';
        return [
            'doc_no' => $o->order_no,
            'title'  => trim("{$L['title']} · {$partner}" . ($o->order_name ? " · {$o->order_name}" : '')),   // 문서 번호는 따로 칸이 있다 ( 12-22 )
            'amount' => (float) $o->total_amount,
            'fields' => array_values(array_filter(array_merge([
                [$L['partner'], $partner],
                [$L['date'], (string) $o->order_date?->toDateString()],
                $o->order_name ? ['건명', $o->order_name] : null,
            ], $this->extraFields($o), [
                ['품목 수', count($lines) . '건'],
                $o->remark ? ['비고', $o->remark] : null,
            ]))),
            'line_cols' => ['item' => '품목', 'qty' => '수량', 'price' => '단가', 'sum' => '금액', 'due' => $L['due']],
            'lines'  => $lines,
        ];
    }

    public function onResult(int $refIdx, object $doc): void {
        $o = ($this->model())::query()->whereKey($refIdx)->lockForUpdate()->first();
        if (!$o || (int) $o->approval_doc_idx !== (int) $doc->approval_doc_idx || !in_array($o->status, ['DRAFT', 'CONFIRMED'], true)) {
            return;
        }
        $fill = match ($doc->status) {
            'APPROVED' => ['approval_status' => 'APPROVED', 'status' => 'CONFIRMED'],
            'REJECTED' => ['approval_status' => 'REJECTED'],
            'CANCELED' => ['approval_status' => 'NONE'],
            default    => null,
        };
        if ($fill) {
            $o->forceFill($fill)->save();
            $this->afterResult($o, $doc);
        }
    }

    // 원본의 지금 상태 ( 결재함 「원본 상태」 · 12-22 )
    public function currentStates(array $refIdxs): array {
        $m = ($this->model())::query()->getModel();
        return ($this->model())::query()->whereIn($m->getKeyName(), $refIdxs)->get([$m->getKeyName(), 'status', 'approval_status', 'approval_doc_idx'])
            ->mapWithKeys(fn ($o) => [(int) $o->getKey() => ['status' => $o->status, 'approval_status' => $o->approval_status, 'approval_doc_idx' => $o->approval_doc_idx ? (int) $o->approval_doc_idx : null]])
            ->all();
    }

    // 결과 뒤 종류별 일 ( 수주 변경 이력 등 )
    protected function afterResult(Model $o, object $doc): void {}
}
