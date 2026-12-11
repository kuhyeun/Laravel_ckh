<?php

namespace MesCore\Order\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use MesCore\Config\Models\Item;
use MesCore\Config\Models\Partner;
use MesCore\Config\Models\Process;
use MesCore\Config\Services\RoutingService;
use MesCore\Http\Concerns\RespondsWithList;
use MesCore\Http\Concerns\SearchesKeyword;
use MesCore\Http\Controller;
use MesCore\Order\Models\SalesOrder;
use MesCore\Order\Models\SalesOrderLine;
use MesCore\Order\Services\RepairItemService;
use MesCore\Order\Services\RepairOrderService;
use MesCore\Order\Services\SalesProgressService;

// 현물수정관리 ( 2005 · 12-09 ) — 방식이 바뀌어 다시 만들 품목 · 규칙은 RepairOrderService ( 3단계 : 품목 · 고객사 직접 입력 · 출하와 잇지 않음 )
//   수주와 같은 표( order_type REPAIR ) — 수주관리 목록에는 나오지 않는다
class RepairOrderController extends Controller {
    use SearchesKeyword, RespondsWithList;

    private const SORTABLE = ['order_no', 'order_date', 'partner_name', 'next_due_date', 'total_amount'];

    private const ATTRIBUTES = [
        'order_date' => '접수일', 'order_name' => '프로젝트명', 'manager_name' => '담당자', 'remark' => '비고', 'lines' => '품목',
        'lines.*.qty' => '수량', 'lines.*.unit_price' => '단가', 'lines.*.due_date' => '납품일', 'lines.*.remark' => '사유',
    ];

    private array $progress = [];   // 지금 페이지 줄의 진행 값
    private array $stock    = [];   // 지금 페이지 줄 품목의 현물 재고 ( 원래 품목 → 현물품 )

    public function __construct(private RepairOrderService $repairs, private RoutingService $routings, private RepairItemService $repairItems) {}

    public function list(Request $request, SalesProgressService $progress) {
        $v = $request->validate([
            'date_basis'  => 'nullable|in:order_date,due_date',
            'from'        => 'nullable|date_format:Y-m-d',
            'to'          => 'nullable|date_format:Y-m-d|after_or_equal:from',
            'keyword'     => 'nullable|string|max:100',
            'partner_idx' => 'nullable|integer',
            'status'      => ['nullable', Rule::in(['CONFIRMED', 'CLOSED', 'CANCELED'])],
        ], [], ['from' => '시작일', 'to' => '종료일']);

        $query = SalesOrder::repair()
            ->select('sales_order.*')
            ->addSelect([
                'partner_name'  => Partner::select('partner_name')->whereColumn('partner.partner_idx', 'sales_order.partner_idx'),
                'next_due_date' => SalesOrderLine::selectRaw('MIN(due_date)')->whereColumn('sales_order_line.sales_order_idx', 'sales_order.sales_order_idx')->where('line_status', 'OPEN'),
            ])
            ->with(['lines.item:item_idx,item_code,item_name,spec,material,spec_unit'])
            ->when($v['partner_idx'] ?? null, fn ($q, $id) => $q->where('partner_idx', $id))
            ->when($v['status'] ?? null, fn ($q, $s) => $q->where('status', $s))
            ->orderByDesc('order_date')->orderByDesc('order_no');

        $from  = $v['from'] ?? null;
        $to    = $v['to'] ?? null;
        $range = function ($q, string $col) use ($from, $to) {
            if ($from) $q->where($col, '>=', $from);
            if ($to)   $q->where($col, '<=', $to);
        };
        if ($from || $to) {
            if (($v['date_basis'] ?? 'order_date') === 'due_date') {
                $query->whereHas('lines', fn ($q) => $range($q, 'due_date'));
            } else {
                $range($query, 'order_date');
            }
        }
        $this->applyKeyword($query, $v['keyword'] ?? null, [
            'order_no'    => fn ($q, $kw) => $q->where('order_no', 'like', $kw),
            'order_name'  => fn ($q, $kw) => $q->where('order_name', 'like', $kw),
            'item_code'   => fn ($q, $kw) => $q->whereHas('lines.item', fn ($r) => $r->where('item_code', 'like', $kw)),
            'item_name'   => fn ($q, $kw) => $q->whereHas('lines.item', fn ($r) => $r->where('item_name', 'like', $kw)),
        ]);

        return $this->listResponse($request, $query, self::SORTABLE, 'orders', fn (SalesOrder $o) => $this->toRow($o), function ($orders) use ($progress) {
            $lines = collect($orders)->flatMap(fn (SalesOrder $o) => $o->lines);
            $this->progress = $progress->forLines($lines);
            $this->stock    = $this->repairItems->stockOf($lines->pluck('item_idx')->all());
        });
    }

    public function show(int $orderIdx) {
        $order = SalesOrder::repair()->with(['partner', 'lines.item'])->find($orderIdx);
        return $order ? response()->json(['order' => $this->toForm($order)]) : response()->json(['message' => 'NotFound'], 404);
    }

    public function formData() {
        return response()->json([
            'partners'  => Partner::where('is_customer', 'Y')->where('is_use', 'Y')->orderBy('partner_name')->forPicker()->get(),
            'processes' => $this->routings->processOptions()->reject(fn (Process $p) => $p->isRmOut())->values(),   // 원자재출고는 넣지 않는다
            'today'     => now()->toDateString(),
        ]);
    }

    // 품목 공정 ( 원자재출고 빼고 ) — 현물수정 공정의 처음 값 · 그 품목의 현물 재고( 현물품이 없으면 null )
    public function itemRouting(int $itemIdx) {
        $base = $this->routings->itemRoutingOf($itemIdx);
        $rm   = Process::where('is_system', 'Y')->where('system_key', Process::SYS_RM_OUT)->pluck('process_idx')->flip();
        $rows = $base ? array_values(array_filter($this->routings->copyRows($base), fn ($r) => !$rm->has((int) $r['process_idx']))) : [];
        return response()->json(['lines' => $rows, 'repair' => $this->repairItems->stockOf([$itemIdx])[$itemIdx] ?? null]);   // + 현물 재고 ( 3단계 )
    }

    // 현물 재고 표 ( 12-11 · 등록 창 위 · 큰 창 ) — 최근 입고 순 10 개씩 ( 더 불러오기 = offset )
    //   order_idx = 수정 중인 현물수정 ( 접수 중에서 빼고 이번 건 출고분은 따로 ) · keyword · partner_idx = 서버에서 거른다 ( 화면에서 거르면 받은 10 개 안에서만 찾는다 )
    public function stockBoard(Request $request) {
        $v = $request->validate([
            'order_idx'   => 'nullable|integer',
            'keyword'     => 'nullable|string|max:100',
            'partner_idx' => 'nullable|integer',
            'offset'      => 'nullable|integer|min:0',
            'limit'       => 'nullable|integer|min:1|max:100',
        ]);
        if (!$this->repairItems->enabled()) {
            return response()->json(['enabled' => false, 'rows' => [], 'total' => 0, 'has_more' => false]);
        }
        $offset = (int) ($v['offset'] ?? 0);
        [$rows, $total] = $this->repairItems->stockBoard(isset($v['order_idx']) ? (int) $v['order_idx'] : null, $v['keyword'] ?? null,
            isset($v['partner_idx']) ? (int) $v['partner_idx'] : null, $offset, (int) ($v['limit'] ?? 10));
        return response()->json(['enabled' => true, 'rows' => $rows, 'total' => $total, 'has_more' => $offset + count($rows) < $total]);
    }

    public function save(Request $request) {
        $idx   = $request->input('sales_order_idx');
        $order = $idx ? SalesOrder::repair()->find($idx) : null;
        if ($idx && !$order) {
            return response()->json(['message' => 'NotFound'], 404);
        }
        $data = $request->validate([
            'order_date'                       => 'required|date_format:Y-m-d',
            'order_name'                       => 'nullable|string|max:100',
            'manager_name'                     => 'nullable|string|max:50',
            'remark'                           => 'nullable|string|max:2000',
            'partner_idx'                      => 'required|integer',
            'lines'                            => 'required|array|min:1|max:200',
            'lines.*.sales_order_line_idx'     => 'nullable|integer',
            'lines.*.item_idx'                 => 'required|integer',
            'lines.*.qty'                      => 'required|numeric|gt:0|max:999999999999',
            'lines.*.unit_price'               => 'nullable|numeric|min:0|max:9999999999999',
            'lines.*.due_date'                 => 'required|date_format:Y-m-d',
            'lines.*.remark'                   => 'nullable|string|max:200',
            'lines.*.routing_lines'            => 'nullable|array|max:100',   // 보내지 않으면( null ) 그대로
        ] + RoutingService::lineRules('lines.*.routing_lines'), [
            'lines.required'       => '품목을 하나 이상 넣으세요.',
            'partner_idx.required' => '고객사를 고르세요.',
            'lines.*.qty.gt' => '수량은 0보다 커야 합니다.',
        ], self::ATTRIBUTES + RoutingService::lineAttributes('lines.*.routing_lines'));

        [$saved, $warnings] = $this->repairs->save($data, $order);
        return response()->json(['message' => 'Success', 'warnings' => $warnings, 'order' => $this->toForm($saved)]);
    }

    public function delete(Request $request) {
        $result = ['deleted' => 0, 'canceled' => 0];
        $orders = $this->picked($request);
        DB::transaction(function () use ($orders, &$result) {
            foreach ($orders as $o) $result[$this->repairs->delete($o)]++;
        });
        return response()->json(['message' => 'Success'] + $result);
    }

    public function status(Request $request) {
        $v = $request->validate(['status' => 'required|in:CLOSED,CONFIRMED']);
        $orders = $this->picked($request);
        DB::transaction(function () use ($orders, $v) {
            foreach ($orders as $o) $this->repairs->changeStatus($o, $v['status']);
        });
        return response()->json(['message' => 'Success', 'changed' => $orders->count()]);
    }

    // ---- 내부 ----

    private function picked(Request $request) {
        $v = $request->validate(['sales_order_idxs' => 'required|array|min:1|max:500', 'sales_order_idxs.*' => 'integer']);
        $orders = SalesOrder::repair()->with('lines')->whereIn('sales_order_idx', $v['sales_order_idxs'])->get();
        abort_if($orders->isEmpty(), 404);
        return $orders;
    }

    // 목록 한 행 = 머리 + 줄( _children )
    private function toRow(SalesOrder $o): array {
        $first = $o->lines->first();
        $count = $o->lines->count();
        $head  = [
            'sales_order_idx' => $o->sales_order_idx,
            'order_no'        => $o->order_no,
            'order_date'      => $o->order_date?->toDateString(),
            'partner_name'    => $o->partner_name,
            'order_name'      => $o->order_name,
            'manager_name'    => $o->manager_name,
            'status'          => $o->status,
        ];
        return $head + [
            'item_summary'  => $first ? Item::labelOf($first->item, $count > 1) . ($count > 1 ? ' 외 ' . ($count - 1) . '건' : '') : '',
            'total_amount'  => (float) $o->total_amount,
            'next_due_date' => $o->next_due_date,
            '_children'     => $o->lines->map(fn (SalesOrderLine $l) => $head + [
                'is_line'              => true,
                'sales_order_line_idx' => $l->sales_order_line_idx,
                'line_no'              => $l->line_no,
                'repair_code'          => $this->stock[$l->item_idx]['item_code'] ?? null,   // 현물품 · 현물 재고 ( 3단계 )
                'repair_qty'           => $this->stock[$l->item_idx]['qty'] ?? null,
                'item_code'            => $l->item?->item_code,
                'item_name'            => $l->item?->item_name,
                'item_spec'            => $l->item?->spec,
                'spec_unit'            => $l->item?->spec_unit,
                'qty'                  => (float) $l->qty,
                'unit_price'           => (float) $l->unit_price,
                'amount'               => (float) $l->amount,
                'due_date'             => $l->due_date?->toDateString(),
                'remark'               => $l->remark,
                'line_status'          => $l->line_status,
                'produced_qty'         => (float) $l->produced_qty,
                'shipped_qty'          => (float) $l->shipped_qty,
                'stage'                => $this->progress[$l->sales_order_line_idx]['stage'] ?? 'NONE',
            ])->values()->all(),
        ];
    }

    private function toForm(SalesOrder $o): array {
        $stock = $this->repairItems->stockOf($o->lines->pluck('item_idx')->all());
        return [
            'sales_order_idx' => $o->sales_order_idx,
            'order_no'        => $o->order_no,
            'order_date'      => $o->order_date?->toDateString(),
            'partner_idx'     => $o->partner_idx,
            'partner_name'    => $o->partner?->partner_name,
            'order_name'      => $o->order_name,
            'manager_name'    => $o->manager_name,
            'remark'          => $o->remark,
            'status'          => $o->status,
            'lines'           => $o->lines->map(function (SalesOrderLine $l) use ($stock) {
                $routing = $this->routings->orderLineRouting($l->sales_order_line_idx);
                return [
                    'sales_order_line_idx' => $l->sales_order_line_idx,
                    'item_idx'             => $l->item_idx,
                    'item_code'            => $l->item?->item_code,
                    'item_name'            => $l->item?->item_name,
                    'item_spec'            => $l->item?->spec,
                    'spec_unit'            => $l->item?->spec_unit,
                    'repair'               => $stock[$l->item_idx] ?? null,
                    'qty'                  => (float) $l->qty,
                    'unit_price'           => (float) $l->unit_price,
                    'due_date'             => $l->due_date?->toDateString(),
                    'remark'               => $l->remark,
                    'line_status'          => $l->line_status,
                    'locked'               => $l->hasDownstream() || $l->hasReference(),
                    'directed_qty'         => $l->directedQty(false),
                    'work_orders'          => $l->directedWorkOrders(),
                    'routing_lines'        => $routing ? $this->routings->linesPayload($routing) : [],
                ];
            })->values()->all(),
        ];
    }
}
