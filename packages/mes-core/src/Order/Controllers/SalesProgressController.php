<?php

namespace MesCore\Order\Controllers;

use MesCore\Http\Controller;
use MesCore\Http\Concerns\SearchesKeyword;
use MesCore\Http\Concerns\RespondsWithList;
use MesCore\Config\Models\Item;
use MesCore\Config\Models\Partner;
use MesCore\Order\Models\SalesOrder;
use MesCore\Order\Models\SalesOrderLine;
use MesCore\Order\Services\SalesProgressService;
use MesCore\Auth\Models\User;
use MesCore\Config\Models\Process;
use MesCore\Config\Models\Routing;
use MesCore\Config\Models\RoutingChangeLog;
use MesCore\Config\Services\RoutingService;
use MesCore\Production\Models\WorkOrder;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

// 수주진행관리 ( SAL-03 · 2002 ) — docs/screens/30-수주.md §10 · 조회만
//   목록 : 서버 페이징 · 한 행 = 수주 + 줄( _children ). 줄마다 지시 · 자재 · 공정 요약 · 출하검사 · 출하 · 단계
//   줄 클릭 → 공정 상세 ( detail ) · [공정 비교] ( routingCompare — 품목 공정 → 수주 공정 → 작업지시 공정 + 변경 이력 · docs/라우팅-3단계-설계.md §4.4 )
class SalesProgressController extends Controller {
    use SearchesKeyword;
    use RespondsWithList;

    private const SORTABLE = ['order_no', 'order_date', 'partner_name', 'next_due_date'];

    // 품목 · 규격 · 재질 = 대표 품목( 취소 아닌 첫 줄 ) / 원자재 입고 · 출고 · 출하일 = 수주 안 줄들 중 가장 늦은 날 ( 11-25 )
    //   줄 값 열이라 머리 행은 비어 보이지만, 한 줄 주문( 합친 행 )은 그 줄 값과 같다
    private function sortable(): array {
        $lines = fn () => DB::table('sales_order_line as ol')
            ->whereColumn('ol.sales_order_idx', 'sales_order.sales_order_idx')
            ->where('ol.line_status', '!=', 'CANCELED');
        $first = fn (string $col) => $lines()
            ->join('item as fi', 'fi.item_idx', '=', 'ol.item_idx')
            ->orderBy('ol.line_no')->limit(1)->select("fi.{$col}");
        // 이 수주 줄을 담은 지시( 취소 제외 )의 자재 출고
        $issues = fn (string $agg) => DB::table('stock_txn_line as il')
            ->join('stock_txn as it', 'it.stock_txn_idx', '=', 'il.stock_txn_idx')
            ->leftJoin('lot as ilot', 'ilot.lot_idx', '=', 'il.lot_idx')
            ->where('it.txn_type', 'ISSUE_WO')
            ->where('it.status', '!=', 'CANCELED')
            ->where('il.line_status', '!=', 'CANCELED')
            ->whereIn('il.work_order_idx', $lines()
                ->join('work_order_source as ws', 'ws.sales_order_line_idx', '=', 'ol.sales_order_line_idx')
                ->join('work_order as w', 'w.work_order_idx', '=', 'ws.work_order_idx')
                ->where('w.status', '!=', 'CANCELED')
                ->select('ws.work_order_idx'))
            ->selectRaw($agg);

        return self::SORTABLE + [
            'item_summary'  => $first('item_code'),
            'item_spec'     => $first('spec'),
            'item_material' => $first('material'),
            'mat_in_at'     => $issues('MAX(ilot.in_at)'),
            'mat_out_at'    => $issues('MAX(it.occurred_at)'),
            'shipped_at'    => $lines()
                ->join('shipment_line as sl', 'sl.sales_order_line_idx', '=', 'ol.sales_order_line_idx')
                ->join('shipment as sh', 'sh.shipment_idx', '=', 'sl.shipment_idx')
                ->where('sh.status', 'DONE')
                ->selectRaw('MAX(sh.shipped_at)'),
        ];
    }

    private array $progress = [];   // 지금 페이지 줄의 진행 값 ( listResponse 의 prepare 에서 한꺼번에 )

    public function __construct(private SalesProgressService $service, private RoutingService $routings) {}

    public function list(Request $request) {
        $v = $request->validate([
            'date_basis'  => 'nullable|in:order_date,due_date',
            'from'        => 'nullable|date_format:Y-m-d',
            'to'          => 'nullable|date_format:Y-m-d|after_or_equal:from',
            'keyword'     => 'nullable|string|max:100',
            'partner_idx' => 'nullable|integer',
            'status'      => 'nullable|in:OPEN,CLOSED',
            'late'        => 'nullable|in:0,1',
        ], [], ['from' => '시작일', 'to' => '종료일']);

        $query = SalesOrder::query()
            ->select('sales_order.*')
            ->addSelect([
                'partner_name'  => Partner::select('partner_name')->whereColumn('partner.partner_idx', 'sales_order.partner_idx'),
                'next_due_date' => SalesOrderLine::selectRaw('MIN(due_date)')
                    ->whereColumn('sales_order_line.sales_order_idx', 'sales_order.sales_order_idx')
                    ->where('line_status', 'OPEN'),
            ])
            ->with(['lines' => fn ($q) => $q->where('line_status', '!=', 'CANCELED'), 'lines.item:item_idx,item_code,item_name,spec,material,spec_unit'])
            ->where('status', '!=', 'CANCELED')
            ->orderByDesc('order_date')
            ->orderByDesc('order_no');

        $this->applyFilters($query, $v);

        return $this->listResponse(
            $request, $query, $this->sortable(), 'orders',
            fn (SalesOrder $o) => $this->toRow($o),
            fn ($orders) => $this->progress = $this->service->forLines($orders->flatMap(fn ($o) => $o->lines)),
        );
    }

    // 고객사 거르기 선택지 ( 수주관리 권한 없이도 쓰게 따로 )
    public function formData() {
        return response()->json([
            'partners'    => Partner::where('is_customer', 'Y')->orderBy('partner_name')->forPicker()->get(),
            'ship_insp_on' => $this->shipInspOn(),   // 출하검사를 쓰는가 ( 11-27 — 끄면 목록 · 상세에서 출하검사 칸을 숨긴다 )
            // [선택 품목 출하] 단추 ( 12-01 ) — 출하관리 쓰기 권한이 있을 때만 ( 출하 창 · 저장은 출하관리 그대로 )
            'can_ship'     => app(\MesCore\Menu\Services\MenuPermissionService::class)->canPageForMe('Shipment/ShipmentManage', 'can_write'),
        ]);
    }

    // 출하검사 사용 ( 시스템 설정 quality.shipping_inspection ) — 전체가 꺼져 있어도 품목 하나라도 켜 두었으면 쓴다
    private function shipInspOn(): bool {
        $p  = app(\MesCore\Basic\Services\PolicyService::class);
        $on = fn ($v) => $v === true || in_array(strtoupper((string) $v), ['Y', '1', 'TRUE'], true);
        if ($on($p->get('quality.shipping_inspection'))) return true;
        return collect($p->overridesOf('quality.shipping_inspection', 'ITEM'))->contains($on);
    }

    // 공정 비교 ( 수주 줄 하나 ) — 맞추기( 같은 공정 · 더함 · 뺌 · 값 다름 )는 화면이 공정 순서로 한다
    //   item  : 지금 품목 공정( ② — 수주 공정의 원본 ) / order : 수주 공정( ③ ) / work_orders : 이 줄을 담은 지시( 취소 제외 )의 공정
    //   logs  : 수주 공정 · 그 지시들의 변경 이력 ( 시간순 )
    public function routingCompare(int $lineIdx) {
        $line = SalesOrderLine::find($lineIdx);
        if (!$line) {
            return response()->json(['message' => 'NotFound'], 404);
        }

        $own  = $this->routings->orderLineRouting($lineIdx);
        $base = $own?->base_routing_idx ? Routing::find($own->base_routing_idx) : null;
        $row  = fn ($l) => [
            'process_idx'    => (int) $l->process_idx,
            'cycle_time_sec' => (float) $l->cycle_time_sec,
            'insp_first'     => $l->insp_first,
            'insp_middle'    => $l->insp_middle,
            'insp_last'      => $l->insp_last,
        ];

        $wos = WorkOrder::with(['ops' => fn ($q) => $q->orderBy('seq')])
            ->whereHas('sources', fn ($q) => $q->where('sales_order_line_idx', $lineIdx))
            ->where('status', '!=', 'CANCELED')
            ->orderBy('work_order_idx')->get();

        $logs = RoutingChangeLog::where(fn ($q) => $q
                ->where(fn ($w) => $w->where('scope', RoutingChangeLog::SCOPE_ORDER_LINE)->where('ref_idx', $lineIdx))
                ->orWhere(fn ($w) => $w->where('scope', RoutingChangeLog::SCOPE_WORK_ORDER)->whereIn('ref_idx', $wos->pluck('work_order_idx'))))
            ->orderBy('log_idx')->get();

        // 이름표 : 공정 · 사람 · 지시번호
        $procIdxs = collect([$own?->lines()->pluck('process_idx'), $base?->lines()->pluck('process_idx'), $wos->flatMap->ops->pluck('process_idx'), $logs->pluck('process_idx')])
            ->flatten()->merge($logs->flatMap(fn ($l) => array_merge(
                array_column($l->before_json['lines'] ?? [], 'process_idx'), array_column($l->after_json['lines'] ?? [], 'process_idx'))))
            ->filter()->unique()->values();
        $people = User::whereIn('account_idx', $logs->pluck('create_account_idx')->unique())->get(['account_idx', 'user_id', 'user_name'])->keyBy('account_idx');
        $woNos  = $wos->pluck('wo_no', 'work_order_idx');

        return response()->json([
            'processes'   => Process::whereIn('process_idx', $procIdxs)->pluck('process_name', 'process_idx'),
            'item'        => $base ? $base->lines()->get()->map($row)->values() : [],
            'order'       => $own ? $own->lines()->get()->map($row)->values() : [],
            'modified'    => $own ? $this->routings->differsFromBase($own) : false,
            'locked'      => $line->directedQty() > 0,
            'work_orders' => $wos->map(fn (WorkOrder $w) => [
                'work_order_idx' => $w->work_order_idx,
                'wo_no'          => $w->wo_no,
                'status'         => $w->status,
                'ops'            => $w->ops->map($row)->values(),
            ])->values(),
            'logs'        => $logs->map(fn (RoutingChangeLog $l) => [
                'log_idx'     => $l->log_idx,
                'at'          => $l->create_datetime?->format('Y-m-d H:i'),
                'by'          => $l->create_account_idx ? ($people[$l->create_account_idx]?->user_name ?: $people[$l->create_account_idx]?->user_id ?? '') : '( 이관 )',
                'target'      => $l->scope === RoutingChangeLog::SCOPE_ORDER_LINE ? '수주 공정' : ($woNos[$l->ref_idx] ?? '작업지시'),
                'scope'       => $l->scope,
                'action'      => $l->action,
                'process_idx' => $l->process_idx,
                'seq_before'  => $l->seq_before,
                'seq_after'   => $l->seq_after,
                'before'      => $l->before_json,
                'after'       => $l->after_json,
            ])->values(),
        ]);
    }

    // 공정 상세 ( 수주 줄 하나 )
    public function detail(int $lineIdx) {
        $line = SalesOrderLine::with(['order.partner:partner_idx,partner_name', 'item:item_idx,item_code,item_name,spec,material,spec_unit'])->find($lineIdx);
        if (!$line || !$line->order) {
            return response()->json(['message' => 'NotFound'], 404);
        }
        return response()->json([
            'line' => [
                'sales_order_line_idx' => $line->sales_order_line_idx,
                'order_no'             => $line->order->order_no,
                'line_no'              => $line->line_no,
                'order_name'           => $line->order->order_name,
                'partner_name'         => $line->order->partner?->partner_name,
                'item_label'           => Item::labelOf($line->item),
                'item_spec'            => $line->item?->spec,
                'item_material'        => $line->item?->material,
                'spec_unit'            => $line->item?->spec_unit,
                'qty'                  => (float) $line->qty,
                'due_date'             => $line->due_date?->toDateString(),
                'line_status'          => $line->line_status,
            ],
            ...$this->service->detail($line),
        ]);
    }

    private function applyFilters(Builder $query, array $v): void {
        $from = $v['from'] ?? null;
        $to   = $v['to'] ?? null;
        if ($from || $to) {
            if (($v['date_basis'] ?? 'order_date') === 'due_date') {
                $query->whereHas('lines', function ($q) use ($from, $to) {
                    if ($from) $q->where('due_date', '>=', $from);
                    if ($to)   $q->where('due_date', '<=', $to);
                });
            } else {
                if ($from) $query->where('order_date', '>=', $from);
                if ($to)   $query->where('order_date', '<=', $to);
            }
        }

        $this->applyKeyword($query, $v['keyword'] ?? null, [
            'order_no'       => fn ($q, $kw) => $q->where('order_no', 'like', $kw),
            'order_name'     => fn ($q, $kw) => $q->where('order_name', 'like', $kw),
            'customer_po_no' => fn ($q, $kw) => $q->where('customer_po_no', 'like', $kw),
            'item_code'      => fn ($q, $kw) => $q->whereHas('lines.item', fn ($r) => $r->where('item_code', 'like', $kw)),
            'item_name'      => fn ($q, $kw) => $q->whereHas('lines.item', fn ($r) => $r->where('item_name', 'like', $kw)),
        ]);

        if (!empty($v['partner_idx'])) {
            $query->where('partner_idx', $v['partner_idx']);
        }

        $status = $v['status'] ?? '';   // 없으면 전체 ( 화면 기본값은 blankFilters 가 늘 보낸다 — 스타일 가이드 §3 )
        if ($status === 'OPEN') {
            $query->whereIn('status', ['DRAFT', 'CONFIRMED']);
        } elseif ($status === 'CLOSED') {
            $query->where('status', 'CLOSED');
        }

        // 납기 지연 : 아직 다 나가지 않은 줄의 납품일이 오늘 전
        if ((string) ($v['late'] ?? '0') === '1') {
            $query->whereHas('lines', fn ($q) => $q->where('line_status', 'OPEN')->where('due_date', '<', now()->toDateString()));
        }
    }

    // 머리 = 수주 · 줄 진행 요약 ( 가장 늦은 줄의 단계 · 지연 줄이 있으면 지연 )
    private function toRow(SalesOrder $o): array {
        $lines    = $o->lines;
        $first    = $lines->first();
        $children = $lines->map(fn (SalesOrderLine $l) => $this->lineRow($o, $l))->values();
        $open     = $children->filter(fn ($c) => !in_array($c['stage'], ['DONE', 'CANCELED'], true));
        $order    = array_flip(SalesProgressService::STAGES);
        $stage    = $open->isEmpty() ? 'DONE' : $open->sortBy(fn ($c) => $order[$c['stage']])->first()['stage'];

        return [
            'sales_order_idx' => $o->sales_order_idx,
            'order_no'        => $o->order_no,
            'is_repair'       => $o->isRepair(),   // 현물수정 표시 ( 12-09 )
            'order_date'      => $o->order_date?->toDateString(),
            'partner_name'    => $o->partner_name,
            'order_name'      => $o->order_name,
            'item_summary'    => $first ? Item::labelOf($first->item) . ($lines->count() > 1 ? ' 외 ' . ($lines->count() - 1) . '건' : '') : '',
            'next_due_date'   => $o->next_due_date,
            'status'          => $o->status,
            'stage'           => $stage,
            'line_done'       => $children->where('stage', 'DONE')->count(),
            // 작업지시를 낸 줄 수 ( 취소 제외 · 11-27 ) — 머리가 미지시인데 지시한 줄이 있으면 화면이 「일부 미지시」
            'line_directed'   => $children->filter(fn ($c) => !in_array($c['stage'], ['NONE', 'CANCELED'], true))->count(),
            'line_count'      => $children->count(),
            'late'            => $children->contains('late', true),
            '_children'       => $children->all(),
        ];
    }

    private function lineRow(SalesOrder $o, SalesOrderLine $l): array {
        return [
            'sales_order_idx'      => $o->sales_order_idx,
            'sales_order_line_idx' => $l->sales_order_line_idx,
            'is_line'              => true,
            'order_no'             => $o->order_no,
            'order_date'           => $o->order_date?->toDateString(),
            'partner_name'         => $o->partner_name,
            'order_name'           => $o->order_name,
            'line_no'              => $l->line_no,
            'item_code'            => $l->item?->item_code,
            'item_name'            => $l->item?->item_name,
            'item_spec'            => $l->item?->spec,
            'item_material'        => $l->item?->material,
            'spec_unit'            => $l->item?->spec_unit,
            'qty'                  => (float) $l->qty,
            'due_date'             => $l->due_date?->toDateString(),
            'line_status'          => $l->line_status,
            'status'               => $o->status,
            'partner_idx'          => $o->partner_idx,
            ...($p = $this->progress[$l->sales_order_line_idx] ?? []),
            'ship_avail'           => $this->shipAvail($o, $l, $p),
        ];
    }

    // 출하 가능 ( 12-01 · [선택 품목 출하] ) = 생산 − 출하검사 불량 폐기( 12-03 ) − 출하 − 출하대기 ( 수주 남은 수량까지 ) · 확정 수주의 진행 중 줄만 ( 출하 창의 수주 줄 고르기와 같은 조건 )
    //   폐기한 것은 다시 생산해야 한다 → 생산 쪽에서만 뺀다 ( 수주 남은 수량은 그대로 )
    private function shipAvail(SalesOrder $o, SalesOrderLine $l, array $p): float {
        if ($o->status !== 'CONFIRMED' || $l->line_status !== 'OPEN') return 0.0;
        $shipped = (float) ($p['shipped_qty'] ?? 0) + (float) ($p['pending_ship_qty'] ?? 0);
        $v = min((float) ($p['produced_qty'] ?? 0) - (float) ($p['scrapped_qty'] ?? 0) - $shipped, (float) $l->qty - (float) $l->repair_qty - $shipped);   // 12-14 : 현물 전환분은 남은 수량에서 뺀다
        return $v > 0.000001 ? round($v, 6) : 0.0;
    }
}
