<?php

namespace MesCore\Order\Controllers;

use MesCore\Auth\Models\User;
use MesCore\Config\Models\Partner;
use MesCore\Order\Models\SalesOrder;
use MesCore\Order\Services\SalesOrderHistory;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * 수주이력관리 ( 2003 · 11-30 · 조회 전용 ) — 「이 수주에 언제 · 누가 · 무엇을 했나」
 *   목록 : 수주관리와 같은 검색( applyFilters ) + 변경 횟수 · 마지막 변경( 일시 · 사람 ) · [변경 있는 것만]
 *   상세 : ① 변경 이력 = sales_order_change_log ( SalesOrderHistory 가 남긴 것 — 이 기능을 만든 뒤부터 )
 *          ② 흐름 = 이미 있는 데이터로 : 등록 · 변경 · 작업지시 · 첫 실적 · 제품 입고 · 출하 등록 / 완료 / 취소 · 거래명세서
 */
class SalesHistoryController extends SalesOrderController {

    public function historyList(Request $request) {
        $v = $request->validate([
            'date_basis'   => 'nullable|in:order_date,due_date',
            'from'         => 'nullable|date_format:Y-m-d',
            'to'           => 'nullable|date_format:Y-m-d|after_or_equal:from',
            'keyword'      => 'nullable|string|max:100',
            'partner_idx'  => 'nullable|integer',
            'status'       => ['nullable', Rule::in(array_merge(['OPEN'], array_keys(SalesOrder::STATUSES)))],
            'changed_only' => 'nullable|boolean',
        ], [], ['from' => '시작일', 'to' => '종료일']);

        $changes = fn () => DB::table('sales_order_change_log as cl')->whereColumn('cl.sales_order_idx', 'sales_order.sales_order_idx')->where('cl.action', '!=', 'CREATE');
        $query = SalesOrder::query()
            ->select('sales_order.*')
            ->addSelect([
                'partner_name'   => Partner::select('partner_name')->whereColumn('partner.partner_idx', 'sales_order.partner_idx'),
                'change_count'   => $changes()->selectRaw('COUNT(*)'),
                'last_change_at' => $changes()->selectRaw('MAX(cl.created_at)'),
                'last_change_by' => $changes()->orderByDesc('cl.log_idx')->limit(1)->select('cl.account_idx'),
            ])
            ->with(['lines.item:item_idx,item_code,item_name,spec,material,item_kind,spec_unit'])
            ->orderByDesc('order_date')->orderByDesc('order_no');
        $this->applyFilters($query, $v);
        if ($request->boolean('changed_only')) {
            $query->whereExists($changes());
        }

        $names = collect();
        return $this->listResponse($request, $query, $this->sortable() + ['change_count' => 'change_count', 'last_change_at' => 'last_change_at'], 'orders',
            function (SalesOrder $o) use (&$names) {
                $lines = $o->lines;
                $first = $lines->first();
                return [
                    'sales_order_idx' => $o->sales_order_idx,
                    'order_no'        => $o->order_no,
                    'order_date'      => $o->order_date?->toDateString(),
                    'partner_name'    => $o->partner_name,
                    'customer_po_no'  => $o->customer_po_no,
                    'item_summary'    => $first ? \MesCore\Config\Models\Item::labelOf($first->item, $lines->count() > 1) . ($lines->count() > 1 ? ' 외 ' . ($lines->count() - 1) . '건' : '') : '',
                    'total_amount'    => (float) $o->total_amount,
                    'status'          => $o->status,
                    'change_count'    => (int) $o->change_count,
                    'last_change_at'  => $o->last_change_at ? substr((string) $o->last_change_at, 0, 16) : null,
                    'last_change_by'  => $o->last_change_by ? ($names[$o->last_change_by] ?? null) : null,
                ];
            },
            function ($rows) use (&$names) { $names = User::namesFor($rows->pluck('last_change_by')); });
    }

    public function historyDetail(int $orderIdx) {
        $order = SalesOrder::with(['lines.item:item_idx,item_code,item_name,spec_unit', 'partner:partner_idx,partner_name'])->find($orderIdx) ?? abort(404, '수주를 찾을 수 없습니다.');
        $lineIds = $order->lines->pluck('sales_order_line_idx')->all() ?: [0];
        $lineNo  = $order->lines->pluck('line_no', 'sales_order_line_idx');
        // 흐름 문구 : 줄 번호 대신 품목 ( 11-30 ) — 「TST-01 테스트용-01 100 EA」 · 같은 품목 줄은 수량을 합친다
        $lineItem = $order->lines->mapWithKeys(fn ($l) => [$l->sales_order_line_idx => ['label' => trim(($l->item?->item_code ?? '') . ' ' . ($l->item?->item_name ?? '')), 'unit' => $l->item?->spec_unit]]);
        $itemsText = fn ($g) => $g->groupBy(fn ($x) => $lineItem[$x->sales_order_line_idx]['label'] ?? '?')
            ->map(fn ($xs, $label) => $label . ' ' . $this->num($xs->sum('qty')) . (($u = $lineItem[$xs->first()->sales_order_line_idx]['unit'] ?? null) ? " {$u}" : ''))
            ->implode(' · ');

        // ① 변경 이력
        $logs  = DB::table('sales_order_change_log')->where('sales_order_idx', $orderIdx)->orderByDesc('log_idx')->get();
        $names = User::namesFor($logs->pluck('account_idx')->push($order->create_account_idx));
        $changes = $logs->map(fn ($l) => [
            'log_idx'      => $l->log_idx,
            'action'       => $l->action,
            'action_label' => SalesOrderHistory::ACTIONS[$l->action] ?? $l->action,
            'at'           => substr((string) $l->created_at, 0, 16),
            'by'           => $names[$l->account_idx] ?? null,
            'changes'      => json_decode($l->changes ?? '[]', true) ?: [],
            'total_before' => $l->total_before === null ? null : (float) $l->total_before,
            'total_after'  => $l->total_after === null ? null : (float) $l->total_after,
        ])->values();

        // ② 흐름 ( 시각 · 종류 · 제목 · 내용 )
        $ev = [];
        $at = fn ($t) => $t ? substr((string) $t, 0, 16) : null;
        // 등록 : 등록 기록이 있으면 그때 줄 수 · 합계 ( 없으면 지금 값 — 이력 기능 전의 수주 )
        $created = $logs->firstWhere('action', 'CREATE');
        $regText = $created ? '품목 ' . count(json_decode($created->changes ?? '[]', true) ?: []) . '개 · ' . number_format((float) $created->total_after) . '원'
            : "지금 품목 {$order->lines->count()}개 · " . number_format((float) $order->total_amount) . '원';
        $ev[] = ['at' => $at($order->create_datetime), 'kind' => 'order', 'title' => '수주 등록', 'detail' => $regText . (($n = $names[$order->create_account_idx] ?? null) ? " · {$n}" : '')];
        foreach ($logs->where('action', '!=', 'CREATE')->sortBy('log_idx') as $l) {   // 같은 분이면 일어난 순서대로
            $c = json_decode($l->changes ?? '[]', true) ?: [];
            $ev[] = ['at' => $at($l->created_at), 'kind' => in_array($l->action, ['CANCEL', 'DELETE'], true) ? 'cancel' : 'change',
                'title' => '수주 ' . (SalesOrderHistory::ACTIONS[$l->action] ?? $l->action),
                'detail' => trim((count($c) ? count($c) . '건 바뀜' : '') . (($n = $names[$l->account_idx] ?? null) ? " · {$n}" : ''), ' ·')];
        }

        // 작업지시
        $wos = DB::table('work_order_source as ws')->join('work_order as w', 'w.work_order_idx', '=', 'ws.work_order_idx')
            ->whereIn('ws.sales_order_line_idx', $lineIds)
            ->get(['w.work_order_idx', 'w.wo_no', 'w.status', 'w.create_datetime', 'ws.sales_order_line_idx', 'ws.qty'])->groupBy('work_order_idx');
        foreach ($wos as $woIdx => $g) {
            $w = $g->first();
            $ev[] = ['at' => $at($w->create_datetime), 'kind' => $w->status === 'CANCELED' ? 'cancel' : 'wo', 'title' => "작업지시 {$w->wo_no}" . ($w->status === 'CANCELED' ? ' ( 취소 )' : ''),
                'detail' => $itemsText($g)];
        }
        if ($wos->isNotEmpty()) {
            $woIds = $wos->keys()->all();
            // 첫 실적
            DB::table('work_order_op_run as r')->join('work_order_op as o', 'o.work_order_op_idx', '=', 'r.work_order_op_idx')->join('work_order as w', 'w.work_order_idx', '=', 'o.work_order_idx')
                ->where('r.is_canceled', 'N')->whereIn('o.work_order_idx', $woIds)->groupBy('w.work_order_idx', 'w.wo_no')
                ->selectRaw('w.wo_no, MIN(COALESCE(r.started_at, r.worked_at)) as first_at')->get()
                ->each(function ($r) use (&$ev, $at) { $ev[] = ['at' => $at($r->first_at), 'kind' => 'run', 'title' => '생산 시작', 'detail' => "{$r->wo_no} 첫 실적"]; });
            // 제품 입고 ( 날짜별 )
            DB::table('stock_txn_line as l')->join('stock_txn as x', 'x.stock_txn_idx', '=', 'l.stock_txn_idx')->join('work_order as w', 'w.work_order_idx', '=', 'l.work_order_idx')
                ->where('x.txn_type', \MesCore\Production\Services\OpResultService::TXN_TYPE)->where('l.line_status', 'DONE')->whereIn('l.work_order_idx', $woIds)
                ->leftJoin('item as i', 'i.item_idx', '=', 'w.item_idx')
                ->groupBy('w.wo_no', 'i.item_code', 'i.item_name', 'i.spec_unit', DB::raw('DATE(x.occurred_at)'))
                ->selectRaw('w.wo_no, i.item_code, i.item_name, i.spec_unit, MAX(x.occurred_at) as at, SUM(l.qty) as qty')->get()
                ->each(function ($r) use (&$ev, $at) { $ev[] = ['at' => $at($r->at), 'kind' => 'stock', 'title' => "제품 입고 {$r->wo_no}",
                    'detail' => trim("{$r->item_code} {$r->item_name}") . ' ' . $this->num($r->qty) . ($r->spec_unit ? " {$r->spec_unit}" : '')]; });
        }

        // 출하
        $ships = DB::table('shipment_line as sl')->join('shipment as s', 's.shipment_idx', '=', 'sl.shipment_idx')->whereIn('sl.sales_order_line_idx', $lineIds)
            ->get(['s.shipment_idx', 's.shipment_no', 's.status', 's.create_datetime', 's.shipped_at', 's.canceled_at', 'sl.sales_order_line_idx', 'sl.qty'])->groupBy('shipment_idx');
        foreach ($ships as $g) {
            $s = $g->first();
            $what = $itemsText($g);
            $ev[] = ['at' => $at($s->create_datetime), 'kind' => 'ship', 'title' => "출하 등록 {$s->shipment_no}", 'detail' => $what];
            if ($s->shipped_at && $s->status !== 'CANCELED') $ev[] = ['at' => $at($s->shipped_at), 'kind' => 'shipped', 'title' => "출하 완료 {$s->shipment_no}", 'detail' => $what];
            if ($s->status === 'CANCELED') $ev[] = ['at' => $at($s->canceled_at ?? $s->create_datetime), 'kind' => 'cancel', 'title' => "출하 취소 {$s->shipment_no}", 'detail' => $what];
        }

        // 거래명세서 ( 출하에서 만든 것 · 수주 줄을 적은 것 )
        DB::table('invoice as i')
            ->where(fn ($q) => $q->whereIn('i.shipment_idx', $ships->keys()->all() ?: [0])
                ->orWhereExists(fn ($e) => $e->from('invoice_line as il')->whereColumn('il.invoice_idx', 'i.invoice_idx')->whereIn('il.sales_order_line_idx', $lineIds)))
            ->get(['i.invoice_no', 'i.trade_date', 'i.create_datetime', 'i.supply', 'i.status'])
            ->each(function ($i) use (&$ev, $at) {
                $ev[] = ['at' => $at($i->create_datetime), 'kind' => $i->status === 'CANCELED' ? 'cancel' : 'invoice', 'title' => "거래명세서 {$i->invoice_no}" . ($i->status === 'CANCELED' ? ' ( 취소 )' : ''),
                    'detail' => "거래일 {$i->trade_date} · 공급가액 " . number_format((float) $i->supply) . '원'];
            });

        usort($ev, fn ($a, $b) => strcmp((string) $a['at'], (string) $b['at']));

        return response()->json([
            'order'    => ['order_no' => $order->order_no, 'partner_name' => $order->partner?->partner_name, 'status' => $order->status, 'total_amount' => (float) $order->total_amount],
            'changes'  => $changes,
            'timeline' => array_values($ev),
        ]);
    }

    private function num($v): string {
        return rtrim(rtrim(number_format((float) $v, 3, '.', ','), '0'), '.');
    }
}
