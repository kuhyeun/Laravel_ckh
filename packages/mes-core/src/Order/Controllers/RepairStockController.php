<?php

namespace MesCore\Order\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use MesCore\Config\Models\Partner;
use MesCore\Config\Models\Warehouse;
use MesCore\Http\Concerns\RespondsWithList;
use MesCore\Http\Concerns\SearchesKeyword;
use MesCore\Http\Controller;
use MesCore\Order\Services\RepairItemService;
use MesCore\Order\Services\RepairStockService;
use MesCore\Production\Models\WorkOrder;
use MesCore\Production\Services\OpResultService;
use MesCore\Stock\Models\Lot;
use MesCore\Stock\Models\StockTxn;

// 현물수정관리 [현물 입고] 탭 ( 12-09 · 현물수정 재설계 2단계 ) — 규칙은 RepairStockService
//   목록 = 현물 입고 전표( IN_REPAIR ) 한 건 한 줄 : 원래( − 줄 ) → 현물( + 줄 )
//   stockLots = 바꿀 수 있는 제품 재고( LOT · 창고 ) / shipped = 출하된 품목 ( 참고만 — 골라도 품목 · 고객사만 채운다 )
//   workOrders = 공정 중 전환할 수 있는 진행 중 작업지시 ( 5단계 · 제품 · 남은 수량 = 지시 − 제품 입고 )
class RepairStockController extends Controller {
    use SearchesKeyword, RespondsWithList;

    private const SORTABLE = ['txn_no', 'occurred_at'];

    public function __construct(private RepairStockService $service) {}

    public function formData(RepairItemService $items) {
        return response()->json([
            'enabled'    => $items->enabled(),
            'warehouses' => Warehouse::options(),
            'partners'   => Partner::where('is_customer', 'Y')->where('is_use', 'Y')->orderBy('partner_name')->forPicker()->get(),
            'modes'      => collect(RepairStockService::MODES)->map(fn ($label, $value) => compact('value', 'label'))->values(),
            'now'        => now()->format('Y-m-d H:i'),
        ]);
    }

    public function list(Request $request) {
        $v = $request->validate([
            'from'    => 'nullable|date_format:Y-m-d',
            'to'      => 'nullable|date_format:Y-m-d|after_or_equal:from',
            'keyword' => 'nullable|string|max:100',
            'mode'    => ['nullable', Rule::in(array_keys(RepairStockService::MODES))],
            'status'  => ['nullable', Rule::in(['DONE', 'CANCELED'])],
        ], [], ['from' => '시작일', 'to' => '종료일']);

        $query = StockTxn::query()->where('txn_type', RepairStockService::TXN_TYPE)
            ->with(['lines.item:item_idx,item_code,item_name,spec,spec_unit', 'lines.lot:lot_idx,lot_no,lot_title,parent_lot_idx', 'lines.warehouse:warehouse_idx,warehouse_name',
                    'partner:partner_idx,partner_name', 'creator:account_idx,user_name',
                    'repairWorkOrder:work_order_idx,wo_no,item_idx', 'repairWorkOrder.item:item_idx,item_code,item_name,spec'])
            ->when($v['from'] ?? null, fn ($q, $d) => $q->where('occurred_at', '>=', $d . ' 00:00:00'))
            ->when($v['to'] ?? null, fn ($q, $d) => $q->where('occurred_at', '<=', $d . ' 23:59:59'))
            ->when($v['mode'] ?? null, fn ($q, $m) => $q->where('remark', RepairStockService::MODES[$m]))
            ->when($v['status'] ?? null, fn ($q, $s) => $q->where('status', $s))
            ->orderByDesc('occurred_at')->orderByDesc('stock_txn_idx');

        $lineHas = fn ($q, $fn) => $q->whereHas('lines', $fn);
        $this->applyKeyword($query, $v['keyword'] ?? null, [
            'txn_no'    => fn ($q, $kw) => $q->where('txn_no', 'like', $kw),
            'item_code' => fn ($q, $kw) => $lineHas($q, fn ($l) => $l->whereHas('item', fn ($i) => $i->where('item_code', 'like', $kw))),
            'item_name' => fn ($q, $kw) => $lineHas($q, fn ($l) => $l->whereHas('item', fn ($i) => $i->where('item_name', 'like', $kw))),
            'lot_no'    => fn ($q, $kw) => $lineHas($q, fn ($l) => $l->whereHas('lot', fn ($x) => Lot::whereNoLike($x, $kw, ''))),
        ]);

        return $this->listResponse($request, $query, self::SORTABLE, 'rows', fn (StockTxn $t) => $this->toRow($t));
    }

    // 바꿀 수 있는 제품 재고 — 사용 중 제품( 현물품 빼고 ) · 재고 > 0 ( 최근 입고 순 200 )
    public function stockLots(Request $request) {
        $v = $request->validate(['keyword' => 'nullable|string|max:100', 'search_field' => 'nullable|string|max:30', 'warehouse_idx' => 'nullable|integer']);
        $q = DB::table('stock_balance as b')
            ->join('item as i', 'i.item_idx', '=', 'b.item_idx')
            ->join('warehouse as w', 'w.warehouse_idx', '=', 'b.warehouse_idx')
            ->leftJoin('lot as l', 'l.lot_idx', '=', 'b.lot_idx')
            ->where('b.qty', '>', 0)->where('i.item_type', 'PRODUCT')->where('i.item_kind', '!=', 'REPAIR')->where('i.is_use', 'Y')
            ->when($v['warehouse_idx'] ?? null, fn ($q, $id) => $q->where('b.warehouse_idx', $id));
        $this->applyKeyword($q, $v['keyword'] ?? null, [
            'item_code' => fn ($q, $kw) => $q->where('i.item_code', 'like', $kw),
            'item_name' => fn ($q, $kw) => $q->where('i.item_name', 'like', $kw),
            'lot_no'    => fn ($q, $kw) => Lot::whereNoLike($q, $kw, 'l'),
        ]);
        $rows = $q->orderByDesc('l.in_at')->orderByDesc('b.stock_balance_idx')->limit(200)
            ->get(['b.stock_balance_idx', 'b.item_idx', 'b.lot_idx', 'b.warehouse_idx', 'b.qty', 'i.item_code', 'i.item_name', 'i.spec as item_spec', 'i.spec_unit',
                   DB::raw(Lot::showSql('l') . ' as lot_no'), 'l.in_at', 'w.warehouse_name'])
            ->map(fn ($r) => [...(array) $r, 'qty' => (float) $r->qty, 'in_at' => $r->in_at ? substr((string) $r->in_at, 0, 10) : null]);
        return response()->json(['rows' => $rows]);
    }

    // 공정 중 전환할 진행 중 작업지시 ( 5단계 ) — 제품( 현물품 아님 ) · 진행 · 남은 수량 > 0 ( 최근 200 )
    public function workOrders(Request $request, OpResultService $results) {
        $v = $request->validate(['keyword' => 'nullable|string|max:100']);
        $q = WorkOrder::query()->with(['item:item_idx,item_code,item_name,spec,spec_unit', 'ops:work_order_op_idx,work_order_idx,seq,status,qty'])
            ->where('status', 'RUN')
            ->whereHas('item', fn ($i) => $i->where('item_type', 'PRODUCT')->where('item_kind', '!=', 'REPAIR'));
        $this->applyKeyword($q, $v['keyword'] ?? null, [
            'wo_no'     => fn ($q, $kw) => $q->where('wo_no', 'like', $kw),
            'item_code' => fn ($q, $kw) => $q->whereHas('item', fn ($i) => $i->where('item_code', 'like', $kw)),
            'item_name' => fn ($q, $kw) => $q->whereHas('item', fn ($i) => $i->where('item_name', 'like', $kw)),
        ]);
        $rows = $q->orderByDesc('work_order_idx')->limit(200)->get()->map(function (WorkOrder $w) use ($results) {
            $received = $results->receivedQty($w);
            return [
                'work_order_idx' => $w->work_order_idx,
                'wo_no'          => $w->wo_no,
                'item_code'      => $w->item?->item_code,
                'item_name'      => $w->item?->item_name,
                'item_spec'      => $w->item?->spec,
                'spec_unit'      => $w->item?->spec_unit,
                'target_qty'     => (float) $w->target_qty,
                'received_qty'   => $received,
                'repair_qty'     => (float) $w->repair_qty,   // 이미 현물 전환한 수량 ( 12-14 )
                'left_qty'       => round(max(0, $w->planQty() - $received), 6),
                'ops_done'       => $w->ops->where('status', 'DONE')->count(),
                'ops_total'      => $w->ops->count(),
                'due_date'       => $w->due_date?->toDateString(),
            ];
        })->filter(fn ($r) => $r['left_qty'] > 0)->values();
        return response()->json(['rows' => $rows]);
    }

    // 출하된 품목 ( 참고 ) — 출하 완료 · 제품 ( 최근 200 )
    public function shipped(Request $request) {
        $v = $request->validate(['keyword' => 'nullable|string|max:100', 'search_field' => 'nullable|string|max:30', 'partner_idx' => 'nullable|integer']);
        $q = DB::table('shipment_line as sl')
            ->join('shipment as s', 's.shipment_idx', '=', 'sl.shipment_idx')
            ->join('partner as p', 'p.partner_idx', '=', 's.partner_idx')
            ->join('item as i', 'i.item_idx', '=', 'sl.item_idx')
            ->where('s.status', 'DONE')->where('i.item_type', 'PRODUCT')->where('i.item_kind', '!=', 'REPAIR')
            ->when($v['partner_idx'] ?? null, fn ($q, $id) => $q->where('s.partner_idx', $id));
        $this->applyKeyword($q, $v['keyword'] ?? null, [
            'shipment_no'  => fn ($q, $kw) => $q->where('s.shipment_no', 'like', $kw),
            'partner_name' => fn ($q, $kw) => $q->where('p.partner_name', 'like', $kw),
            'item_code'    => fn ($q, $kw) => $q->where('i.item_code', 'like', $kw),
            'item_name'    => fn ($q, $kw) => $q->where('i.item_name', 'like', $kw),
            'lot_no'       => fn ($q, $kw) => $q->whereExists(fn ($e) => $e->from('shipment_pick as k')->join('lot as l', 'l.lot_idx', '=', 'k.lot_idx')
                ->whereColumn('k.shipment_line_idx', 'sl.shipment_line_idx')->where(fn ($x) => Lot::whereNoLike($x, $kw, 'l'))),
        ]);
        $rows = $q->orderByDesc('s.shipped_at')->orderByDesc('sl.shipment_line_idx')->limit(200)
            ->get(['sl.shipment_line_idx', 'sl.qty', 'sl.item_idx', 's.shipment_no', 's.shipped_at', 's.partner_idx', 'p.partner_name',
                   'i.item_code', 'i.item_name', 'i.spec as item_spec', 'i.spec_unit']);
        $lots = DB::table('shipment_pick as k')->join('lot as l', 'l.lot_idx', '=', 'k.lot_idx')
            ->whereIn('k.shipment_line_idx', $rows->pluck('shipment_line_idx')->all())
            ->orderBy('l.lot_no')->get(['k.shipment_line_idx', DB::raw(Lot::showSql('l') . ' as lot_no')])->groupBy('shipment_line_idx');
        return response()->json(['rows' => $rows->map(fn ($r) => [...(array) $r,
            'qty'        => (float) $r->qty,
            'shipped_at' => substr((string) $r->shipped_at, 0, 10),
            'lot_nos'    => ($lots[$r->shipment_line_idx] ?? collect())->pluck('lot_no')->unique()->implode(', '),
        ])]);
    }

    public function save(Request $request) {
        $v = $request->validate([
            'mode'              => ['required', Rule::in(array_keys(RepairStockService::MODES))],
            'stock_balance_idx' => 'nullable|required_if:mode,STOCK|integer',
            'item_idx'          => 'nullable|required_if:mode,SHIPPED|integer',
            'work_order_idx'    => 'nullable|required_if:mode,WIP|integer',
            'partner_idx'       => 'nullable|integer',
            'qty'               => 'required|numeric|gt:0|max:9999999999',
            'warehouse_idx'     => 'nullable|required_unless:mode,STOCK|integer',
            'occurred_at'       => 'required|date',
            'remark'            => 'nullable|string|max:200',
        ], [
            'stock_balance_idx.required_if' => '바꿀 재고를 고르세요.',
            'item_idx.required_if'          => '품목을 고르세요.',
            'work_order_idx.required_if'    => '작업지시를 고르세요.',
            'warehouse_idx.required_unless' => '받을 창고를 고르세요.',
        ], ['qty' => '수량', 'occurred_at' => '입고 일시', 'remark' => '사유']);

        [$txn, $warnings] = $this->service->receive($v);
        return response()->json(['txn_no' => $txn->txn_no, 'warnings' => $warnings]);
    }

    public function cancel(Request $request) {
        $v = $request->validate(['stock_txn_idxs' => 'required|array|min:1|max:200', 'stock_txn_idxs.*' => 'integer']);
        // 하나라도 막히면 모두 그대로 ( 한 트랜잭션 )
        DB::transaction(fn () => collect($v['stock_txn_idxs'])->each(fn ($id) => $this->service->cancel((int) $id)));
        return response()->json(['canceled' => count($v['stock_txn_idxs'])]);
    }

    // 한 전표 = 한 행 : 원래( − 줄 · 출하품이면 없음 ) → 현물( + 줄 )
    private function toRow(StockTxn $t): array {
        $from = $t->lines->first(fn ($l) => (float) $l->pass_qty < 0);
        $to   = $t->lines->first(fn ($l) => (float) $l->pass_qty > 0);
        $wo   = $t->repairWorkOrder;   // 공정 중 전환 — 원래 = 그 지시의 품목 · 지시 번호
        return [
            'stock_txn_idx'  => $t->stock_txn_idx,
            'txn_no'         => $t->txn_no,
            'occurred_at'    => $t->occurred_at?->format('Y-m-d H:i'),
            'mode_label'     => $t->remark,
            'status'         => $t->status,
            'partner_name'   => $t->partner?->partner_name,
            'from_item'      => $from?->item ? ['item_code' => $from->item->item_code, 'item_name' => $from->item->item_name, 'item_spec' => $from->item->spec]
                : ($wo?->item ? ['item_code' => $wo->item->item_code, 'item_name' => $wo->item->item_name, 'item_spec' => $wo->item->spec] : null),
            'from_lot_no'    => $from?->lot?->lot_no,
            'wo_no'          => $wo?->wo_no,
            'from_warehouse' => $from?->warehouse?->warehouse_name,
            'item_code'      => $to?->item?->item_code,
            'item_name'      => $to?->item?->item_name,
            'item_spec'      => $to?->item?->spec,
            'spec_unit'      => $to?->item?->spec_unit,
            'lot_no'         => $to?->lot?->lot_no,
            'warehouse_name' => $to?->warehouse?->warehouse_name,
            'qty'            => $to ? (float) $to->pass_qty : 0,
            'remark'         => $to?->remark,
            'creator_name'   => $t->creator?->user_name,
        ];
    }
}
