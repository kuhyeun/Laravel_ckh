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
use MesCore\Order\Models\RepairLink;
use MesCore\Order\Models\SalesOrder;
use MesCore\Order\Services\RepairStockService;
use MesCore\Stock\Models\Lot;
use MesCore\Stock\Models\StockTxn;
use MesCore\Stock\Models\StockTxnLine;

// 현물수정관리 [현물 입고] 탭 ( 12-09 · 현물수정 재설계 2단계 ) — 규칙은 RepairStockService
//   목록 = 현물 입고 줄( IN_REPAIR 의 + 줄 ) 한 행 : 원래( − 줄 · 지시 · 공정 ) → 현물 ( 12-15 · 전에는 전표 한 건 한 행 )
//   stockLots = 바꿀 수 있는 제품 재고( LOT · 창고 ) / shipped = 출하된 품목 ( 참고만 — 골라도 품목 · 고객사만 채운다 )
//   2차 ( 12-15 ) : 입고는 생산완료품 · 출하품만 ( 공정 중은 공정실적 [현물 전환] — 목록에는 그대로 나온다 )
//     목록 줄마다 연결 상태( 미연결 / 일부 / 연결됨 ) · 연결된 수주번호 · orderLines = 연결할 수 있는 열린 현물수정 수주 줄
//     links = 입고 줄 하나의 연결들 · link / unlink = [연결] / [연결 해제] ( 규칙은 RepairStockService )
class RepairStockController extends Controller {
    use SearchesKeyword, RespondsWithList;

    private const SORTABLE = ['txn_no' => 't.txn_no', 'occurred_at' => 't.occurred_at'];

    private array $opNames = [];   // 공정 중 전환 입고 줄 → 공정 이름 ( 목록 한 페이지 )

    public function __construct(private RepairStockService $service) {}

    public function formData(RepairItemService $items) {
        return response()->json([
            'enabled'    => $items->enabled(),
            'warehouses' => Warehouse::options(),
            'partners'   => Partner::where('is_customer', 'Y')->where('is_use', 'Y')->orderBy('partner_name')->forPicker()->get(),
            'modes'      => collect(RepairStockService::MODES)->only(RepairStockService::TAB_MODES)->map(fn ($label, $value) => compact('value', 'label'))->values(),
            'now'        => now()->format('Y-m-d H:i'),
            // 마지막으로 현물을 받은 창고 — 입고 대기에서 열 때 기본값 ( 12-16 · 못 쓰는 창고면 화면 선택지에 없어 비워 둔다 )
            'last_warehouse_idx' => DB::table('stock_txn_line as l')->join('stock_txn as t', 't.stock_txn_idx', '=', 'l.stock_txn_idx')
                ->where('t.txn_type', RepairStockService::TXN_TYPE)->where('t.status', 'DONE')->where('l.pass_qty', '>', 0)
                ->orderByDesc('l.stock_txn_line_idx')->value('l.warehouse_idx'),
        ]);
    }

    public function list(Request $request) {
        $v = $request->validate([
            'from'    => 'nullable|date_format:Y-m-d',
            'to'      => 'nullable|date_format:Y-m-d|after_or_equal:from',
            'keyword' => 'nullable|string|max:100',
            'mode'    => ['nullable', Rule::in(array_keys(RepairStockService::MODES))],
            'status'  => ['nullable', Rule::in(['DONE', 'CANCELED'])],
            'link'    => ['nullable', Rule::in(['NONE', 'PART', 'FULL'])],   // 연결 상태 ( 12-15 )
        ], [], ['from' => '시작일', 'to' => '종료일']);

        // 12-15 : 한 행 = 현물 입고 줄( + 줄 ) — 공정 중 전환은 공정마다 줄이 나뉜다 · 연결도 줄 단위
        $query = StockTxnLine::query()
            ->join('stock_txn as t', 't.stock_txn_idx', '=', 'stock_txn_line.stock_txn_idx')
            ->select('stock_txn_line.*')
            ->where('t.txn_type', RepairStockService::TXN_TYPE)->where('stock_txn_line.pass_qty', '>', 0)
            ->with(['item:item_idx,item_code,item_name,spec,spec_unit', 'lot:lot_idx,lot_no,lot_title,parent_lot_idx', 'warehouse:warehouse_idx,warehouse_name',
                    'txn.lines.item:item_idx,item_code,item_name,spec', 'txn.lines.lot:lot_idx,lot_no,lot_title', 'txn.lines.warehouse:warehouse_idx,warehouse_name',
                    'txn.partner:partner_idx,partner_name', 'txn.creator:account_idx,user_name',
                    'txn.repairWorkOrder:work_order_idx,wo_no,item_idx', 'txn.repairWorkOrder.item:item_idx,item_code,item_name,spec',
                    'repairLinks.orderLine:sales_order_line_idx,sales_order_idx', 'repairLinks.orderLine.order:sales_order_idx,order_no'])
            ->when($v['from'] ?? null, fn ($q, $d) => $q->where('t.occurred_at', '>=', $d . ' 00:00:00'))
            ->when($v['to'] ?? null, fn ($q, $d) => $q->where('t.occurred_at', '<=', $d . ' 23:59:59'))
            ->when($v['mode'] ?? null, fn ($q, $m) => $q->where('t.remark', RepairStockService::MODES[$m]))
            ->when($v['status'] ?? null, fn ($q, $s) => $q->where('t.status', $s))
            ->when($v['link'] ?? null, function ($q, $state) {
                // 이 줄의 연결 합 · 입고 수량으로 미연결 / 일부 / 연결됨
                $linked = '(SELECT COALESCE(SUM(rl.qty), 0) FROM repair_link rl WHERE rl.stock_txn_line_idx = stock_txn_line.stock_txn_line_idx)';
                match ($state) {
                    'NONE' => $q->whereRaw("{$linked} <= 0.000001"),
                    'PART' => $q->whereRaw("{$linked} > 0.000001")->whereRaw("{$linked} < stock_txn_line.pass_qty - 0.000001"),
                    'FULL' => $q->whereRaw("{$linked} > 0.000001")->whereRaw("{$linked} >= stock_txn_line.pass_qty - 0.000001"),
                };
            })
            ->orderByDesc('t.occurred_at')->orderByDesc('t.stock_txn_idx')->orderBy('stock_txn_line.line_no');

        // 검색어 : 전표의 어느 줄이든 ( 원래 품번으로도 찾게 )
        $txnLineHas = fn ($q, $fn) => $q->whereHas('txn.lines', $fn);
        $this->applyKeyword($query, $v['keyword'] ?? null, [
            'txn_no'    => fn ($q, $kw) => $q->where('t.txn_no', 'like', $kw),
            'item_code' => fn ($q, $kw) => $txnLineHas($q, fn ($l) => $l->whereHas('item', fn ($i) => $i->where('item_code', 'like', $kw))),
            'item_name' => fn ($q, $kw) => $txnLineHas($q, fn ($l) => $l->whereHas('item', fn ($i) => $i->where('item_name', 'like', $kw))),
            'lot_no'    => fn ($q, $kw) => $txnLineHas($q, fn ($l) => $l->whereHas('lot', fn ($x) => Lot::whereNoLike($x, $kw, ''))),
        ]);

        // 공정 중 전환 줄의 공정 이름 ( 재공 이력 REPAIR → 공정 ) — 페이지 줄을 한꺼번에
        $prepare = function ($lines) {
            $opOf = DB::table('wip_txn')->whereIn('repair_line_idx', collect($lines)->pluck('stock_txn_line_idx')->all() ?: [0])
                ->where('kind', 'REPAIR')->where('is_reversal', 'N')->pluck('work_order_op_idx', 'repair_line_idx');
            $ops = \MesCore\Production\Models\WorkOrderOp::with('process')->whereIn('work_order_op_idx', $opOf->values()->all() ?: [0])->get()->keyBy('work_order_op_idx');
            $results = app(\MesCore\Production\Services\OpResultService::class);
            $this->opNames = $opOf->map(fn ($opIdx) => ($op = $ops->get($opIdx)) ? $results->opName($op) : null)->all();
        };

        return $this->listResponse($request, $query, self::SORTABLE, 'rows', fn (StockTxnLine $l) => $this->toRow($l), $prepare);
    }

    // 바꿀 수 있는 제품 재고 — 사용 중 제품( 현물품 빼고 ) · 재고 > 0 ( 최근 입고 순 200 )
    public function stockLots(Request $request) {
        $v = $request->validate(['keyword' => 'nullable|string|max:100', 'search_field' => 'nullable|string|max:30', 'warehouse_idx' => 'nullable|integer', 'item_idx' => 'nullable|integer']);
        $q = DB::table('stock_balance as b')
            ->join('item as i', 'i.item_idx', '=', 'b.item_idx')
            ->join('warehouse as w', 'w.warehouse_idx', '=', 'b.warehouse_idx')
            ->leftJoin('lot as l', 'l.lot_idx', '=', 'b.lot_idx')
            ->where('b.qty', '>', 0)->where('i.item_type', 'PRODUCT')->where('i.item_kind', '!=', 'REPAIR')->where('i.is_use', 'Y')
            ->when($v['warehouse_idx'] ?? null, fn ($q, $id) => $q->where('b.warehouse_idx', $id))
            ->when($v['item_idx'] ?? null, fn ($q, $id) => $q->where('b.item_idx', $id));   // 입고 대기에서 열면 그 품목만 ( 12-16 )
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
            'mode'              => ['required', Rule::in(RepairStockService::TAB_MODES)],
            'stock_balance_idx' => 'nullable|required_if:mode,STOCK|integer',
            'item_idx'          => 'nullable|required_if:mode,SHIPPED|integer',
            'partner_idx'       => 'nullable|integer',
            'sales_order_line_idx' => 'nullable|integer',   // 바로 연결할 현물수정 수주 줄 ( 선택 · 12-15 )
            'qty'               => 'required|numeric|gt:0|max:9999999999',
            'warehouse_idx'     => 'nullable|required_unless:mode,STOCK|integer',
            'occurred_at'       => 'required|date',
            'remark'            => 'nullable|string|max:200',
        ], [
            'stock_balance_idx.required_if' => '바꿀 재고를 고르세요.',
            'item_idx.required_if'          => '품목을 고르세요.',
            'warehouse_idx.required_unless' => '받을 창고를 고르세요.',
        ], ['qty' => '수량', 'occurred_at' => '입고 일시', 'remark' => '사유']);

        [$txn, $warnings] = $this->service->receive($v);
        return response()->json(['txn_no' => $txn->txn_no, 'warnings' => $warnings]);
    }

    // 연결할 수 있는 현물수정 수주 줄 ( 12-15 ) — 수주 미확정 · 확정 · 줄 진행 · 남은( 수량 − 연결 ) > 0 · 납기 순 200
    //   item_idx = 원래 품목 ( 입고 줄의 현물품이면 그 원래 품목으로 바꿔 찾는다 ) · 없으면 전체 = 현물 입고 탭 「입고 대기」 ( 12-16 )
    public function orderLines(Request $request) {
        $v = $request->validate(['item_idx' => 'nullable|integer', 'keyword' => 'nullable|string|max:100', 'search_field' => 'nullable|string|max:30']);
        $itemIdx = (int) ($v['item_idx'] ?? 0);
        if ($itemIdx && ($base = (int) DB::table('item')->where('item_idx', $itemIdx)->where('item_kind', 'REPAIR')->value('base_item_idx'))) {
            $itemIdx = $base;
        }
        $linked = DB::table('repair_link')->groupBy('sales_order_line_idx')->select('sales_order_line_idx', DB::raw('SUM(qty) as linked_qty'));
        $q = DB::table('sales_order_line as ol')
            ->join('sales_order as o', 'o.sales_order_idx', '=', 'ol.sales_order_idx')
            ->join('item as i', 'i.item_idx', '=', 'ol.item_idx')
            ->leftJoin('partner as p', 'p.partner_idx', '=', 'o.partner_idx')
            ->leftJoinSub($linked, 'k', 'k.sales_order_line_idx', '=', 'ol.sales_order_line_idx')
            ->where('o.order_type', SalesOrder::TYPE_REPAIR)->whereIn('o.status', SalesOrder::EDITABLE_STATUSES)->where('ol.line_status', 'OPEN')
            ->whereRaw('ol.qty - COALESCE(k.linked_qty, 0) > 0.000001')
            ->when($itemIdx, fn ($q, $id) => $q->where('ol.item_idx', $id));
        $this->applyKeyword($q, $v['keyword'] ?? null, [
            'order_no'     => fn ($q, $kw) => $q->where('o.order_no', 'like', $kw),
            'partner_name' => fn ($q, $kw) => $q->where('p.partner_name', 'like', $kw),
            'item_code'    => fn ($q, $kw) => $q->where('i.item_code', 'like', $kw),
            'item_name'    => fn ($q, $kw) => $q->where('i.item_name', 'like', $kw),
        ]);
        $total = (clone $q)->count();
        $rows = $q->orderByRaw('ol.due_date IS NULL')->orderBy('ol.due_date')->orderBy('o.order_no')->orderBy('ol.line_no')->limit(200)
            ->get(['ol.sales_order_line_idx', 'ol.item_idx', 'ol.line_no', 'ol.qty', 'ol.due_date', 'ol.remark', 'o.order_no', 'o.order_date', 'o.partner_idx', 'p.partner_name',
                   'i.item_code', 'i.item_name', 'i.spec as item_spec', 'i.spec_unit', DB::raw('COALESCE(k.linked_qty, 0) as linked_qty')])
            ->map(fn ($r) => [...(array) $r,
                'qty'        => (float) $r->qty,
                'linked_qty' => (float) $r->linked_qty,
                'left_qty'   => round((float) $r->qty - (float) $r->linked_qty, 6),
                'due_date'   => $r->due_date ? substr((string) $r->due_date, 0, 10) : null,
                'order_date' => $r->order_date ? substr((string) $r->order_date, 0, 10) : null,
            ]);
        return response()->json(['rows' => $rows, 'total' => $total]);
    }

    // 입고 줄 하나의 연결들 ( [연결] 창 )
    public function links(Request $request) {
        $v    = $request->validate(['stock_txn_line_idx' => 'required|integer']);
        $line = StockTxnLine::with(['txn:stock_txn_idx,txn_no,status,partner_idx', 'txn.partner:partner_idx,partner_name', 'item:item_idx,item_code,item_name,spec,spec_unit,base_item_idx', 'lot:lot_idx,lot_no,lot_title'])
            ->find($v['stock_txn_line_idx']);
        if (!$line || !$line->txn) {
            return response()->json(['message' => '현물 입고를 찾을 수 없습니다.'], 404);
        }
        $links = RepairLink::where('stock_txn_line_idx', $line->stock_txn_line_idx)
            ->with(['orderLine:sales_order_line_idx,sales_order_idx,line_no,qty,due_date', 'orderLine.order:sales_order_idx,order_no,partner_idx', 'orderLine.order.partner:partner_idx,partner_name'])
            ->orderBy('repair_link_idx')->get();
        return response()->json([
            'line'  => [
                'stock_txn_line_idx' => $line->stock_txn_line_idx,
                'txn_no'             => $line->txn->txn_no,
                'status'             => $line->txn->status,
                'partner_idx'        => $line->txn->partner_idx,
                'partner_name'       => $line->txn->partner?->partner_name,
                'item_idx'           => $line->item_idx,
                'base_item_idx'      => $line->item?->base_item_idx,
                'base_item_code'     => $line->item?->base_item_idx ? DB::table('item')->where('item_idx', $line->item->base_item_idx)->value('item_code') : null,
                'item_code'          => $line->item?->item_code,
                'item_name'          => $line->item?->item_name,
                'item_spec'          => $line->item?->spec,
                'spec_unit'          => $line->item?->spec_unit,
                'lot_no'             => $line->lot?->lot_no,
                'qty'                => (float) $line->pass_qty,
                'unlinked_qty'       => round(max(0, (float) $line->pass_qty - (float) $links->sum('qty')), 6),
            ],
            'links' => $links->map(fn (RepairLink $l) => [
                'repair_link_idx' => $l->repair_link_idx,
                'order_no'        => $l->orderLine?->order?->order_no,
                'partner_idx'     => $l->orderLine?->order?->partner_idx,
                'partner_name'    => $l->orderLine?->order?->partner?->partner_name,
                'due_date'        => $l->orderLine?->due_date?->toDateString(),
                'order_qty'       => (float) $l->orderLine?->qty,
                'qty'             => (float) $l->qty,
                'issued_qty'      => (float) $l->issued_qty,
            ])->values(),
        ]);
    }

    // ---- 수주 쪽 [연결] ( 12-15 · 현물수정 수주 창 — 반대 방향 · 연결 · 해제는 link / unlink 그대로 ) ----

    // 수주 줄 하나 + 그 연결들
    public function orderLinks(Request $request) {
        $v  = $request->validate(['sales_order_line_idx' => 'required|integer']);
        $ol = DB::table('sales_order_line as ol')
            ->join('sales_order as o', 'o.sales_order_idx', '=', 'ol.sales_order_idx')
            ->join('item as i', 'i.item_idx', '=', 'ol.item_idx')
            ->leftJoin('partner as p', 'p.partner_idx', '=', 'o.partner_idx')
            ->where('ol.sales_order_line_idx', $v['sales_order_line_idx'])->where('o.order_type', SalesOrder::TYPE_REPAIR)
            ->first(['ol.sales_order_line_idx', 'ol.item_idx', 'ol.qty', 'ol.due_date', 'ol.line_status', 'o.order_no', 'o.status', 'o.partner_idx', 'p.partner_name',
                     'i.item_code', 'i.item_name', 'i.spec as item_spec', 'i.spec_unit']);
        if (!$ol) {
            return response()->json(['message' => '현물수정 수주 줄을 찾을 수 없습니다.'], 404);
        }
        $links = RepairLink::where('sales_order_line_idx', $ol->sales_order_line_idx)
            ->with(['receiptLine:stock_txn_line_idx,stock_txn_idx,lot_idx,warehouse_idx,pass_qty', 'receiptLine.txn:stock_txn_idx,txn_no,occurred_at,partner_idx',
                    'receiptLine.txn.partner:partner_idx,partner_name', 'receiptLine.lot:lot_idx,lot_no,lot_title', 'receiptLine.warehouse:warehouse_idx,warehouse_name'])
            ->orderBy('repair_link_idx')->get();
        $linked = (float) $links->sum('qty');
        return response()->json([
            'line'  => [...(array) $ol,
                'qty'        => (float) $ol->qty,
                'due_date'   => $ol->due_date ? substr((string) $ol->due_date, 0, 10) : null,
                'open'       => in_array($ol->status, SalesOrder::EDITABLE_STATUSES, true) && $ol->line_status === 'OPEN',
                'linked_qty' => round($linked, 6),
                'left_qty'   => round(max(0, (float) $ol->qty - $linked), 6),
            ],
            'links' => $links->map(fn (RepairLink $l) => [
                'repair_link_idx' => $l->repair_link_idx,
                'txn_no'          => $l->receiptLine?->txn?->txn_no,
                'occurred_at'     => $l->receiptLine?->txn?->occurred_at?->format('Y-m-d'),
                'partner_name'    => $l->receiptLine?->txn?->partner?->partner_name,
                'lot_no'          => $l->receiptLine?->lot?->lot_no,
                'warehouse_name'  => $l->receiptLine?->warehouse?->warehouse_name,
                'qty'             => (float) $l->qty,
                'issued_qty'      => (float) $l->issued_qty,
            ])->values(),
        ]);
    }

    // 수주 줄에 연결할 수 있는 현물 입고 줄 — 그 품목의 현물품 · 입고 완료 · 미연결 > 0 ( 입고가 이른 순 )
    public function receiptLines(Request $request) {
        $v      = $request->validate(['sales_order_line_idx' => 'required|integer', 'keyword' => 'nullable|string|max:100', 'search_field' => 'nullable|string|max:30']);
        $itemIdx = (int) DB::table('sales_order_line')->where('sales_order_line_idx', $v['sales_order_line_idx'])->value('item_idx');
        $linked = DB::table('repair_link')->groupBy('stock_txn_line_idx')->select('stock_txn_line_idx', DB::raw('SUM(qty) as linked_qty'));
        $q = DB::table('stock_txn_line as l')
            ->join('stock_txn as t', 't.stock_txn_idx', '=', 'l.stock_txn_idx')
            ->join('item as i', 'i.item_idx', '=', 'l.item_idx')
            ->leftJoin('lot', 'lot.lot_idx', '=', 'l.lot_idx')
            ->leftJoin('warehouse as w', 'w.warehouse_idx', '=', 'l.warehouse_idx')
            ->leftJoin('partner as p', 'p.partner_idx', '=', 't.partner_idx')
            ->leftJoinSub($linked, 'k', 'k.stock_txn_line_idx', '=', 'l.stock_txn_line_idx')
            ->where('t.txn_type', RepairStockService::TXN_TYPE)->where('t.status', 'DONE')->where('l.line_status', 'DONE')->where('l.pass_qty', '>', 0)
            ->where('i.item_kind', 'REPAIR')->where('i.base_item_idx', $itemIdx ?: 0)
            ->whereRaw('l.pass_qty - COALESCE(k.linked_qty, 0) > 0.000001');
        $this->applyKeyword($q, $v['keyword'] ?? null, [
            'txn_no'       => fn ($q, $kw) => $q->where('t.txn_no', 'like', $kw),
            'partner_name' => fn ($q, $kw) => $q->where('p.partner_name', 'like', $kw),
            'lot_no'       => fn ($q, $kw) => $q->where('lot.lot_no', 'like', $kw),
        ]);
        $rows = $q->orderBy('t.occurred_at')->orderBy('l.stock_txn_line_idx')->limit(200)
            ->get(['l.stock_txn_line_idx', 'l.pass_qty', 't.txn_no', 't.occurred_at', 't.partner_idx', 'p.partner_name', 'lot.lot_no', 'w.warehouse_name',
                   'i.item_code', 'i.item_name', 'i.spec_unit', DB::raw('COALESCE(k.linked_qty, 0) as linked_qty')])
            ->map(fn ($r) => [...(array) $r,
                'qty'          => (float) $r->pass_qty,
                'linked_qty'   => (float) $r->linked_qty,
                'unlinked_qty' => round((float) $r->pass_qty - (float) $r->linked_qty, 6),
                'occurred_at'  => $r->occurred_at ? substr((string) $r->occurred_at, 0, 10) : null,
            ]);
        return response()->json(['rows' => $rows]);
    }

    public function link(Request $request) {
        $v = $request->validate([
            'stock_txn_line_idx'   => 'required|integer',
            'sales_order_line_idx' => 'required|integer',
            'qty'                  => 'required|numeric|gt:0|max:9999999999',
        ], ['sales_order_line_idx.required' => '연결할 수주 줄을 고르세요.'], ['qty' => '연결 수량']);
        $warnings = $this->service->link((int) $v['stock_txn_line_idx'], (int) $v['sales_order_line_idx'], (float) $v['qty']);
        return response()->json(['warnings' => $warnings]);
    }

    public function unlink(Request $request) {
        $v = $request->validate(['repair_link_idx' => 'required|integer']);
        $this->service->unlink((int) $v['repair_link_idx']);
        return response()->json(['ok' => true]);
    }

    public function cancel(Request $request) {
        $v = $request->validate(['stock_txn_idxs' => 'required|array|min:1|max:200', 'stock_txn_idxs.*' => 'integer']);
        // 하나라도 막히면 모두 그대로 ( 한 트랜잭션 )
        DB::transaction(fn () => collect($v['stock_txn_idxs'])->each(fn ($id) => $this->service->cancel((int) $id)));
        return response()->json(['canceled' => count($v['stock_txn_idxs'])]);
    }

    // 한 행 = 현물 입고 줄( + 줄 ) : 원래( 같은 전표의 − 줄 · 출하품이면 없음 · 공정 중이면 지시 · 공정 ) → 현물
    private function toRow(StockTxnLine $to): array {
        $t      = $to->txn;
        $from   = $t->lines->first(fn ($l) => (float) $l->pass_qty < 0);
        $wo     = $t->repairWorkOrder;
        $links  = $to->repairLinks;
        $got    = (float) $to->pass_qty;
        $linked = (float) $links->sum('qty');
        $opName = $this->opNames[$to->stock_txn_line_idx] ?? null;
        return [
            'stock_txn_idx'  => $t->stock_txn_idx,
            'line_idx'       => $to->stock_txn_line_idx,   // 연결하는 입고 줄 ( 12-15 · 그리드 행 키 )
            'txn_no'         => $t->txn_no,
            'occurred_at'    => $t->occurred_at?->format('Y-m-d H:i'),
            'mode_label'     => $t->remark,
            'status'         => $t->status,
            'partner_name'   => $t->partner?->partner_name,
            'from_item'      => $from?->item ? ['item_code' => $from->item->item_code, 'item_name' => $from->item->item_name, 'item_spec' => $from->item->spec]
                : ($wo?->item ? ['item_code' => $wo->item->item_code, 'item_name' => $wo->item->item_name, 'item_spec' => $wo->item->spec] : null),
            'from_lot_no'    => $from?->lot?->lot_no,
            'wo_no'          => $wo ? trim("{$wo->wo_no} " . ($opName ?? '')) : null,   // 공정 중 전환 — 지시 · 공정
            'from_warehouse' => $from?->warehouse?->warehouse_name,
            'item_code'      => $to->item?->item_code,
            'item_name'      => $to->item?->item_name,
            'item_spec'      => $to->item?->spec,
            'spec_unit'      => $to->item?->spec_unit,
            'lot_no'         => $to->lot?->lot_no,
            'warehouse_name' => $to->warehouse?->warehouse_name,
            'qty'            => $got,
            'linked_qty'     => round($linked, 6),
            'link_state'     => $linked <= 0.000001 ? 'NONE' : ($linked < $got - 0.000001 ? 'PART' : 'FULL'),
            'linked_orders'  => $links->map(fn ($l) => $l->orderLine?->order?->order_no)->filter()->unique()->implode(', '),
            'remark'         => $to->remark,
            'creator_name'   => $t->creator?->user_name,
        ];
    }
}
