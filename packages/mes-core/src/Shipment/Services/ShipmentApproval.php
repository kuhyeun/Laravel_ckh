<?php

namespace MesCore\Shipment\Services;

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use MesCore\Approval\Services\ApprovalTarget;
use MesCore\Config\Models\Item;
use MesCore\Shipment\Models\Shipment;

/**
 * 출하 ↔ 전자결재 ( 12-21 · Phase 2a — 간이 승인을 대체 )
 *   요약 : 고객사 · 출하 예정일 · 출고지 · 담당자 + 줄( 품목 · 수량 · 단가 · 금액 ) · 금액 = Σ 수량 × 단가 ( 단가가 하나도 없으면 없음 )
 *   결과 : 출하대기이고 그 결재 문서일 때만 approval_status 를 바꾼다 ( 승인 · 반려 · 회수 → 요청 전 )
 */
class ShipmentApproval implements ApprovalTarget {
    use \MesCore\Support\FormatsQty;

    public function meta(int $refIdx): array {
        $s = Shipment::with(['partner', 'site', 'lines.item', 'lines.salesOrderLine.order'])->findOrFail($refIdx);
        $amount  = null;
        $lines   = [];
        foreach ($s->lines as $l) {
            $sum = $l->unit_price !== null ? (float) $l->qty * (float) $l->unit_price : null;
            if ($sum !== null) $amount = ($amount ?? 0) + $sum;
            $so = $l->salesOrderLine;
            $lines[] = [
                'item'  => Item::labelOf($l->item),
                'order' => $so?->order ? "{$so->order->order_no} #{$so->line_no}" : '',
                'qty'   => $this->num((float) $l->qty) . ($l->item?->spec_unit ? " {$l->item->spec_unit}" : ''),
                'price' => $l->unit_price !== null ? number_format((float) $l->unit_price) : '',
                'sum'   => $sum !== null ? number_format($sum) : '',
            ];
        }
        $partner = $s->partner?->partner_name ?? '';
        return [
            'doc_no' => $s->shipment_no,
            'title'  => trim("출하 · {$partner}"),   // 문서 번호는 따로 칸이 있다 ( 12-22 )
            'amount' => $amount,
            'fields' => array_values(array_filter([
                ['고객사', $partner],
                ['출하 예정일', (string) $s->plan_date?->toDateString()],
                $s->site ? ['출고지', $s->site->site_name] : null,
                $s->ship_address ? ['주소', $s->ship_address] : null,
                $s->manager_name ? ['출하 담당자', $s->manager_name] : null,
                ['품목 수', count($lines) . '건'],
                $s->remark ? ['비고', $s->remark] : null,
            ])),
            'line_cols' => ['item' => '품목', 'order' => '수주', 'qty' => '수량', 'price' => '단가', 'sum' => '금액'],
            'lines'  => $lines,
        ];
    }

    public function onResult(int $refIdx, object $doc): void {
        $s = Shipment::whereKey($refIdx)->lockForUpdate()->first();
        if (!$s || $s->status !== 'WAIT' || (int) $s->approval_doc_idx !== (int) $doc->approval_doc_idx) {
            return;
        }
        $fill = match ($doc->status) {
            'APPROVED' => ['approval_status' => 'APPROVED', 'approved_by' => Auth::id(), 'approved_at' => now(), 'reject_reason' => null],
            'REJECTED' => ['approval_status' => 'REJECTED', 'approved_by' => Auth::id(), 'approved_at' => now(), 'reject_reason' => mb_substr((string) $doc->reject_reason, 0, 200)],
            'CANCELED' => ['approval_status' => 'NONE', 'approval_requested_by' => null, 'approval_requested_at' => null, 'approved_by' => null, 'approved_at' => null, 'reject_reason' => null],
            default    => null,
        };
        if ($fill) {
            $s->fill($fill)->save();
        }
    }

    // 원본의 지금 상태 ( 결재함 「원본 상태」 · 12-22 )
    public function currentStates(array $refIdxs): array {
        return Shipment::whereIn('shipment_idx', $refIdxs)->get(['shipment_idx', 'status', 'approval_status', 'approval_doc_idx'])
            ->mapWithKeys(fn ($s) => [(int) $s->shipment_idx => ['status' => $s->status, 'approval_status' => $s->approval_status, 'approval_doc_idx' => $s->approval_doc_idx ? (int) $s->approval_doc_idx : null]])
            ->all();
    }
}
