<?php

namespace MesCore\Order\Services;

use Illuminate\Database\Eloquent\Model;
use MesCore\Approval\Services\OrderApprovalTarget;
use MesCore\Order\Models\SalesOrder;

/**
 * 수주 ↔ 전자결재 ( 12-21 · 2b · A안 — 승인되면 확정 · 확정 전에는 생산계획 · 작업지시 못 함 ) — 공통은 OrderApprovalTarget
 *   결과로 상태가 바뀌면 수주 변경 이력( 수주이력관리 )에도 남긴다
 */
class SalesOrderApproval extends OrderApprovalTarget {

    private ?array $before = null;

    protected function model(): string {
        return SalesOrder::class;
    }

    protected function labels(): array {
        return ['partner' => '고객사', 'date' => '수주일', 'due' => '납품일', 'title' => '수주'];
    }

    protected function extraFields(Model $o): array {
        return array_values(array_filter([
            $o->customer_po_no ? ['고객 발주번호', $o->customer_po_no] : null,
            $o->manager_name ? ['담당자', $o->manager_name] : null,
        ]));
    }

    public function onResult(int $refIdx, object $doc): void {
        $o = SalesOrder::find($refIdx);
        $this->before = $o ? app(SalesOrderHistory::class)->snapshot($o) : null;
        parent::onResult($refIdx, $doc);
    }

    protected function afterResult(Model $o, object $doc): void {
        if ($this->before && $doc->status === 'APPROVED') {
            app(SalesOrderHistory::class)->record($o->sales_order_idx, 'STATUS', $this->before, app(SalesOrderHistory::class)->snapshot($o));
        }
    }
}
