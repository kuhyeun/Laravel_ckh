<?php

namespace MesCore\Order\Services;

use MesCore\Order\Models\SalesOrder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * 수주 변경 이력 ( 11-30 · 수주이력관리 ) — 표 sales_order_change_log
 *   snapshot() 으로 바뀌기 전 · 뒤를 찍고 record() 가 바뀐 칸만 남긴다
 *   머리 : 수주일 · 고객사 · 프로젝트명 · 고객 발주번호 · 담당자 · 비고 · 상태
 *   줄   : 추가 · 삭제 · 바뀜( 품목 · 수량 · 단가 · 금액 · 납품일 · 비고 ) — 수주 줄 IDX 로 짝을 맞춘다
 *   수정인데 바뀐 게 없으면 남기지 않는다 · 등록은 줄 목록 · 합계를 남긴다
 */
class SalesOrderHistory {

    public const ACTIONS = ['CREATE' => '등록', 'UPDATE' => '수정', 'STATUS' => '상태 변경', 'DATES' => '날짜 수정', 'CANCEL' => '취소', 'DELETE' => '삭제'];

    private const HEAD = [
        'order_date' => '수주일', 'partner' => '고객사', 'order_name' => '프로젝트명', 'customer_po_no' => '고객 발주번호',
        'manager_name' => '담당자', 'remark' => '비고', 'status' => '상태',
    ];
    private const LINE = ['item' => '품목', 'qty' => '수량', 'unit_price' => '단가', 'amount' => '금액', 'due_date' => '납품일', 'remark' => '비고'];

    /** 지금 수주의 모습 ( 비교용 ) */
    public function snapshot(SalesOrder $order): array {
        $order = SalesOrder::with(['partner:partner_idx,partner_name', 'lines.item:item_idx,item_code,item_name,spec_unit'])->find($order->sales_order_idx) ?? $order;
        $num = fn ($v) => $v === null ? null : rtrim(rtrim(number_format((float) $v, 6, '.', ''), '0'), '.');
        return [
            'order_no' => $order->order_no,
            'total'    => (float) $order->total_amount,
            'head'     => [
                'order_date'     => $order->order_date?->toDateString(),
                'partner'        => $order->partner?->partner_name,
                'order_name'     => $order->order_name,
                'customer_po_no' => $order->customer_po_no,
                'manager_name'   => $order->manager_name,
                'remark'         => $order->remark,
                'status'         => SalesOrder::STATUSES[$order->status] ?? $order->status,
            ],
            'lines' => $order->lines->mapWithKeys(fn ($l) => [$l->sales_order_line_idx => [
                'line_no'    => (int) $l->line_no,
                'item'       => trim(($l->item?->item_code ?? '') . ' ' . ($l->item?->item_name ?? '')),
                'unit'       => $l->item?->spec_unit,
                'qty'        => $num($l->qty),
                'unit_price' => $num($l->unit_price),
                'amount'     => $num($l->amount),
                'due_date'   => $l->due_date?->toDateString(),
                'remark'     => $l->remark,
            ]])->all(),
        ];
    }

    /** 바뀐 칸만 남긴다 ( 수정 · 날짜 수정인데 바뀐 게 없으면 남기지 않음 ) */
    public function record(int $orderIdx, string $action, ?array $before, ?array $after): void {
        $changes = [];
        if ($action === 'CREATE') {
            foreach ($after['lines'] ?? [] as $l) {
                $changes[] = ['scope' => 'line', 'kind' => 'add', 'line_no' => $l['line_no'], 'item' => $l['item'], 'unit' => $l['unit'], 'qty' => $l['qty'], 'unit_price' => $l['unit_price'], 'due_date' => $l['due_date']];
            }
        } else {
            $b = $before ?? ['head' => [], 'lines' => []];
            $a = $after ?? ['head' => [], 'lines' => []];
            if ($after !== null) {
                foreach (self::HEAD as $k => $label) {
                    $x = $b['head'][$k] ?? null; $y = $a['head'][$k] ?? null;
                    if ((string) $x !== (string) $y) $changes[] = ['scope' => 'head', 'field' => $label, 'before' => $x, 'after' => $y];
                }
                foreach ($a['lines'] as $id => $l) {
                    $o = $b['lines'][$id] ?? null;
                    if (!$o) {
                        $changes[] = ['scope' => 'line', 'kind' => 'add', 'line_no' => $l['line_no'], 'item' => $l['item'], 'unit' => $l['unit'], 'qty' => $l['qty'], 'unit_price' => $l['unit_price'], 'due_date' => $l['due_date']];
                        continue;
                    }
                    $fields = [];
                    foreach (self::LINE as $k => $label) {
                        if ((string) ($o[$k] ?? '') !== (string) ($l[$k] ?? '')) $fields[] = ['field' => $label, 'before' => $o[$k], 'after' => $l[$k]];
                    }
                    if ($fields) $changes[] = ['scope' => 'line', 'kind' => 'change', 'line_no' => $l['line_no'], 'item' => $l['item'], 'unit' => $l['unit'], 'fields' => $fields];
                }
                foreach ($b['lines'] as $id => $o) {
                    if (!isset($a['lines'][$id])) $changes[] = ['scope' => 'line', 'kind' => 'remove', 'line_no' => $o['line_no'], 'item' => $o['item'], 'unit' => $o['unit'], 'qty' => $o['qty']];
                }
            }
            if (in_array($action, ['UPDATE', 'DATES', 'STATUS'], true) && !$changes) return;
        }

        DB::table('sales_order_change_log')->insert([
            'sales_order_idx' => $orderIdx,
            'order_no'        => $after['order_no'] ?? $before['order_no'] ?? '',
            'action'          => $action,
            'changes'         => json_encode($changes, JSON_UNESCAPED_UNICODE),
            'total_before'    => $before['total'] ?? null,
            'total_after'     => $after['total'] ?? null,
            'account_idx'     => Auth::id(),
            'created_at'      => now(),
        ]);
    }
}
