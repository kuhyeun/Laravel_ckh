<?php

namespace MesCore\Purchase\Services;

use MesCore\Approval\Services\OrderApprovalTarget;
use MesCore\Purchase\Models\PurchaseOrder;

/**
 * 발주 ↔ 전자결재 ( 12-21 · 2b · A안 — 승인되면 확정 · 확정 전에는 입고 못 함 ) — 공통은 OrderApprovalTarget
 */
class PurchaseOrderApproval extends OrderApprovalTarget {

    protected function model(): string {
        return PurchaseOrder::class;
    }

    protected function labels(): array {
        return ['partner' => '구매처', 'date' => '발주일', 'due' => '입고 예정일', 'title' => '발주'];
    }
}
