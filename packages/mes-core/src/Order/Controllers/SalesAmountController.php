<?php

namespace MesCore\Order\Controllers;

use MesCore\Config\Models\Partner;
use MesCore\Order\Models\SalesOrder;
use MesCore\Order\Models\SalesOrderLine;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * 수주금액관리 ( 2004 · 11-30 · 조회 전용 ) — 수주 금액 · 출하 금액 · 거래명세서 금액 · 차이
 *   목록 · 검색 = 수주관리와 같다 ( 트리 : 수주 → 품목 줄 · applyFilters 그대로 )
 *   줄 금액
 *     수주 금액   = 수주 줄 금액 ( 수량 × 수주 단가 )
 *     출하        = 출하 완료( DONE ) 출하 줄만 — 수량 합 · 금액 = 출하 수량 × 출하 줄 단가( 없으면 수주 단가 )
 *     명세서 금액 = 유효( ACTIVE ) 거래명세서의 공급가액 — 줄에 수주 줄이 적혀 있으면 그 줄 / 출하 명세서의 빈 줄은 그 출하의 같은 품목 줄에 수량 비율로
 *     미출하      = ( 수주 수량 − 출하 수량 ) × 수주 단가 ( 넘게 나가면 음수 )
 *     단가 차이   = 출하 금액 − 출하 수량 × 수주 단가 ( 출하 때 단가를 바꾼 만큼 )
 *     차이        = 수주 금액 − 출하 금액 ( = 미출하 + ( − 단가 차이 ) )
 *   위 합계 = 검색 조건 전체 · 「차이 있는 것만」 = 수주 금액 ≠ 출하 금액
 */
class SalesAmountController extends SalesOrderController {

    public function amountList(Request $request) {
        $v = $request->validate([
            'date_basis'  => 'nullable|in:order_date,due_date',
            'from'        => 'nullable|date_format:Y-m-d',
            'to'          => 'nullable|date_format:Y-m-d|after_or_equal:from',
            'keyword'     => 'nullable|string|max:100',
            'partner_idx' => 'nullable|integer',
            'status'      => ['nullable', Rule::in(array_merge(['OPEN'], array_keys(SalesOrder::STATUSES)))],
            'diff_only'   => 'nullable|boolean',
        ], [], ['from' => '시작일', 'to' => '종료일']);

        $query = SalesOrder::query()
            ->select('sales_order.*')
            ->addSelect(['partner_name' => Partner::select('partner_name')->whereColumn('partner.partner_idx', 'sales_order.partner_idx')])
            ->with(['lines.item:item_idx,item_code,item_name,spec,material,item_kind,spec_unit'])
            ->orderByDesc('order_date')->orderByDesc('order_no');
        $this->applyFilters($query, $v);
        if ($request->boolean('diff_only')) {
            $query->whereRaw('ROUND(sales_order.total_amount, 2) <> ROUND(COALESCE((' . self::SHIPPED_SQL . '), 0), 2)');
        }

        // 위 합계 ( 검색 조건 전체 )
        $allLines = SalesOrderLine::whereIn('sales_order_idx', (clone $query)->reorder()->select('sales_order.sales_order_idx'))
            ->where('line_status', '!=', 'CANCELED')->get(['sales_order_line_idx', 'qty', 'unit_price', 'amount']);
        $m = $this->amountMaps($allLines->pluck('sales_order_line_idx')->all());
        $summary = ['order' => 0.0, 'ship' => 0.0, 'invoice' => 0.0, 'unship' => 0.0, 'price_diff' => 0.0];
        foreach ($allLines as $l) {
            $a = $this->lineAmounts($l, $m);
            $summary['order'] += $a['amount']; $summary['ship'] += $a['ship_amount']; $summary['invoice'] += $a['invoice_amount'];
            $summary['unship'] += $a['unship_amount']; $summary['price_diff'] += $a['price_diff'];
        }

        $res = $this->listResponse($request, $query, $this->sortable(), 'orders', fn (SalesOrder $o) => $this->toAmountRow($o, $m));
        return $res->setData(array_merge((array) $res->getData(true), ['summary' => array_map(fn ($x) => round($x, 2), $summary)]));
    }

    // 수주 한 건의 출하 완료 금액 ( 차이 있는 것만 거르기 )
    private const SHIPPED_SQL = "SELECT SUM(sl.qty * COALESCE(sl.unit_price, sol.unit_price)) FROM shipment_line sl
        JOIN shipment s ON s.shipment_idx = sl.shipment_idx AND s.status = 'DONE'
        JOIN sales_order_line sol ON sol.sales_order_line_idx = sl.sales_order_line_idx
        WHERE sol.sales_order_idx = sales_order.sales_order_idx";

    /** 수주 줄 IDX → 출하 수량 · 출하 금액 · 명세서 금액 */
    private function amountMaps(array $lineIds): array {
        $ship = []; $inv = [];
        if (!$lineIds) return ['ship' => $ship, 'inv' => $inv];
        foreach (array_chunk($lineIds, 1000) as $ids) {
            // 출하 완료
            DB::table('shipment_line as sl')->join('shipment as s', 's.shipment_idx', '=', 'sl.shipment_idx')
                ->join('sales_order_line as sol', 'sol.sales_order_line_idx', '=', 'sl.sales_order_line_idx')
                ->where('s.status', 'DONE')->whereIn('sl.sales_order_line_idx', $ids)
                ->groupBy('sl.sales_order_line_idx')
                ->selectRaw('sl.sales_order_line_idx as id, SUM(sl.qty) as qty, SUM(sl.qty * COALESCE(sl.unit_price, sol.unit_price)) as amt')
                ->get()->each(function ($r) use (&$ship) { $ship[$r->id] = ['qty' => (float) $r->qty, 'amt' => (float) $r->amt]; });

            // 명세서 ① 수주 줄이 적힌 줄
            DB::table('invoice_line as il')->join('invoice as i', 'i.invoice_idx', '=', 'il.invoice_idx')
                ->where('i.status', 'ACTIVE')->whereIn('il.sales_order_line_idx', $ids)
                ->groupBy('il.sales_order_line_idx')->selectRaw('il.sales_order_line_idx as id, SUM(il.supply) as amt')
                ->get()->each(function ($r) use (&$inv) { $inv[$r->id] = ($inv[$r->id] ?? 0) + (float) $r->amt; });
        }

        // 명세서 ② 출하 명세서의 빈 줄 → 그 출하의 같은 품목 줄에 수량 비율로
        $shipLines = DB::table('shipment_line')->whereIn('shipment_idx', DB::table('shipment_line')->whereIn('sales_order_line_idx', $lineIds)->select('shipment_idx'))
            ->get(['shipment_idx', 'item_idx', 'sales_order_line_idx', 'qty']);
        if ($shipLines->isNotEmpty()) {
            $loose = DB::table('invoice_line as il')->join('invoice as i', 'i.invoice_idx', '=', 'il.invoice_idx')
                ->where('i.status', 'ACTIVE')->whereNull('il.sales_order_line_idx')
                ->whereIn('i.shipment_idx', $shipLines->pluck('shipment_idx')->unique()->all())
                ->groupBy('i.shipment_idx', 'il.item_idx')->selectRaw('i.shipment_idx, il.item_idx, SUM(il.supply) as amt')->get();
            $want  = array_flip($lineIds);
            $group = $shipLines->groupBy(fn ($l) => $l->shipment_idx . ':' . $l->item_idx);
            foreach ($loose as $x) {
                $ls  = $group[$x->shipment_idx . ':' . $x->item_idx] ?? collect();
                $sum = (float) $ls->sum('qty');
                foreach ($ls as $l) {
                    if (!$l->sales_order_line_idx || !isset($want[$l->sales_order_line_idx])) continue;
                    $share = $sum > 0 ? (float) $l->qty / $sum : 1 / max(1, $ls->count());
                    $inv[$l->sales_order_line_idx] = ($inv[$l->sales_order_line_idx] ?? 0) + (float) $x->amt * $share;
                }
            }
        }
        return ['ship' => $ship, 'inv' => $inv];
    }

    private function lineAmounts($l, array $m): array {
        $id   = $l->sales_order_line_idx;
        $qty  = (float) $l->qty; $price = (float) $l->unit_price; $amount = (float) $l->amount;
        $sq   = $m['ship'][$id]['qty'] ?? 0.0;
        $sa   = $m['ship'][$id]['amt'] ?? 0.0;
        return [
            'amount'         => $amount,
            'ship_qty'       => $sq,
            'ship_amount'    => round($sa, 2),
            'invoice_amount' => round($m['inv'][$id] ?? 0.0, 2),
            'unship_amount'  => round(($qty - $sq) * $price, 2),
            'price_diff'     => round($sa - $sq * $price, 2),
            'diff'           => round($amount - $sa, 2),
        ];
    }

    private function toAmountRow(SalesOrder $o, array $m): array {
        $children = $o->lines->map(function (SalesOrderLine $l) use ($o, $m) {
            $a = $l->line_status === 'CANCELED'
                ? ['amount' => 0.0, 'ship_qty' => 0.0, 'ship_amount' => 0.0, 'invoice_amount' => 0.0, 'unship_amount' => 0.0, 'price_diff' => 0.0, 'diff' => 0.0]
                : $this->lineAmounts($l, $m);
            return [
                'sales_order_idx'      => $o->sales_order_idx,
                'sales_order_line_idx' => $l->sales_order_line_idx,
                'is_line'              => true,
                'order_no'             => $o->order_no,
                'order_date'           => $o->order_date?->toDateString(),
                'partner_name'         => $o->partner_name,
                'line_no'              => $l->line_no,
                'item_code'            => $l->item?->item_code,
                'item_name'            => $l->item?->item_name,
                'item_spec'            => $l->item?->spec,
                'item_kind'            => $l->item?->item_kind,
                'spec_unit'            => $l->item?->spec_unit,
                'qty'                  => (float) $l->qty,
                'unit_price'           => (float) $l->unit_price,
                'due_date'             => $l->due_date?->toDateString(),
                'line_status'          => $l->line_status,
            ] + $a;
        });
        $sum = fn ($k) => round((float) $children->sum($k), 2);
        $first = $o->lines->first();
        return [
            'sales_order_idx' => $o->sales_order_idx,
            'order_no'        => $o->order_no,
            'order_date'      => $o->order_date?->toDateString(),
            'partner_name'    => $o->partner_name,
            'item_summary'    => $first ? \MesCore\Config\Models\Item::labelOf($first->item, $o->lines->count() > 1) . ($o->lines->count() > 1 ? ' 외 ' . ($o->lines->count() - 1) . '건' : '') : '',
            'status'          => $o->status,
            'amount'          => $sum('amount'),
            'ship_amount'     => $sum('ship_amount'),
            'invoice_amount'  => $sum('invoice_amount'),
            'unship_amount'   => $sum('unship_amount'),
            'price_diff'      => $sum('price_diff'),
            'diff'            => $sum('diff'),
            '_children'       => $children->values()->all(),
        ];
    }
}
