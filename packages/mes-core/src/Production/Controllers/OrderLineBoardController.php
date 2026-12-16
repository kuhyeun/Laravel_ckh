<?php

namespace MesCore\Production\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use MesCore\Config\Services\BomService;
use MesCore\Config\Services\RoutingService;
use MesCore\Http\Concerns\RespondsWithList;
use MesCore\Http\Concerns\SearchesKeyword;
use MesCore\Http\Controller;
use MesCore\Order\Models\SalesOrder;
use MesCore\Production\Services\ProductionPlanService;

// 생산계획관리 · 작업지시관리의 [수주 목록] 탭 ( 12-16 ) — 수주 품목 줄 하나 = 한 행 · 누르면 계획 / 지시 등록 창
//   kind = plan      : 남은 = 수주 − 계획 − 계획 없이 바로 지시한 수량 ( 바로 지시한 수주가 미계획에 계속 남지 않게 )
//          workOrder : 남은 = 수주 − 지시 ( WorkOrderService::remainingQty 와 같은 기준 )
//   계획 · 지시는 취소 · 부적합품 재생산을 뺀다 · 품목은 제품 대분류만 · 미확정 · 취소 수주는 나오지 않는다
//   state = OPEN : 확정 수주의 진행 중 줄 · 남은 > 0 ( 미계획 / 미작업지시 — 일부 포함 · 화면 기본 ) / DONE : 남은 = 0 / 없으면 전체( 마감 포함 )
class OrderLineBoardController extends Controller {
    use RespondsWithList, SearchesKeyword;

    private const EPS = 0.000001;

    private const SORTABLE = ['order_no' => 'o.order_no', 'order_date' => 'o.order_date', 'partner_name' => 'p.partner_name', 'item_code' => 'i.item_code', 'due_date' => 'l.due_date'];

    private array $plans = [];   // 수주 줄 → 지시할 수량이 남은 계획들 ( 목록 한 페이지 )
    private array $pk    = [];   // 공정 열쇠
    private array $mk    = [];   // 자재 열쇠

    public function __construct(private ProductionPlanService $planService, private RoutingService $routings, private BomService $boms) {}

    protected function listTieBreaker(): ?string {
        return 'l.sales_order_line_idx';
    }

    public function list(Request $request, string $kind) {
        $v = $request->validate([
            'keyword'      => 'nullable|string|max:100',
            'search_field' => 'nullable|string|max:30',
            'state'        => 'nullable|in:OPEN,DONE',
            'count'        => 'nullable|in:0,1',   // 탭 숫자만
        ]);
        $planned = DB::table('production_plan_source as s')->join('production_plan as pp', 'pp.production_plan_idx', '=', 's.production_plan_idx')
            ->where('pp.status', '!=', 'CANCELED')->whereNull('pp.rework_action_idx')
            ->groupBy('s.sales_order_line_idx')->selectRaw('s.sales_order_line_idx, SUM(s.qty) as qty');
        $directed = DB::table('work_order_source as s')->join('work_order as w', 'w.work_order_idx', '=', 's.work_order_idx')
            ->where('w.status', '!=', 'CANCELED')->whereNull('w.rework_action_idx')
            ->groupBy('s.sales_order_line_idx')
            ->selectRaw('s.sales_order_line_idx, SUM(s.qty) as qty, SUM(CASE WHEN w.production_plan_idx IS NULL THEN s.qty ELSE 0 END) as direct_qty');
        $remain = $kind === 'plan'
            ? '( l.qty - COALESCE(pl.qty, 0) - COALESCE(wo.direct_qty, 0) )'
            : '( l.qty - COALESCE(wo.qty, 0) )';

        $q = DB::table('sales_order_line as l')
            ->join('sales_order as o', 'o.sales_order_idx', '=', 'l.sales_order_idx')
            ->join('item as i', 'i.item_idx', '=', 'l.item_idx')
            ->leftJoin('partner as p', 'p.partner_idx', '=', 'o.partner_idx')
            ->leftJoinSub($planned, 'pl', 'pl.sales_order_line_idx', '=', 'l.sales_order_line_idx')
            ->leftJoinSub($directed, 'wo', 'wo.sales_order_line_idx', '=', 'l.sales_order_line_idx')
            ->where('i.item_type', 'PRODUCT')
            ->whereNotIn('o.status', ['DRAFT', 'CANCELED'])->where('l.line_status', '!=', 'CANCELED');
        $countOnly = $request->boolean('count');
        match ($countOnly ? 'OPEN' : ($v['state'] ?? '')) {
            'OPEN'  => $q->where('o.status', 'CONFIRMED')->where('l.line_status', 'OPEN')->whereRaw("{$remain} > " . self::EPS),
            'DONE'  => $q->whereRaw("{$remain} <= " . self::EPS),
            default => null,
        };
        if ($countOnly) {
            return response()->json(['count' => $q->count()]);
        }
        $this->applyKeyword($q, $v['keyword'] ?? null, [
            'order_no'     => fn ($q, $kw) => $q->where('o.order_no', 'like', $kw),
            'partner_name' => fn ($q, $kw) => $q->where('p.partner_name', 'like', $kw),
            'item_code'    => fn ($q, $kw) => $q->where('i.item_code', 'like', $kw),
            'item_name'    => fn ($q, $kw) => $q->where('i.item_name', 'like', $kw),
        ]);
        $q->orderByRaw('l.due_date IS NULL')->orderBy('l.due_date')->orderBy('o.order_no')->orderBy('l.line_no')
            ->select(['l.sales_order_line_idx', 'l.sales_order_idx', 'l.line_no', 'l.item_idx', 'l.qty', 'l.due_date', 'l.line_status',
                'o.order_no', 'o.order_date', 'o.order_type', 'o.status', 'p.partner_name',
                'i.item_code', 'i.item_name', 'i.spec', 'i.material', 'i.spec_unit'])
            ->selectRaw("COALESCE(pl.qty, 0) as planned_qty, COALESCE(wo.qty, 0) as directed_qty, {$remain} as remain_qty");

        return $this->listResponse($request, $q, self::SORTABLE, 'rows', fn ($r) => $this->toRow($r), fn ($rows) => $this->prepare(collect($rows)->pluck('sales_order_line_idx')->all()));
    }

    private function prepare(array $lineIdxs): void {
        if (!$lineIdxs) {
            return;
        }
        $this->pk = $this->routings->orderLineProcessKeys($lineIdxs);
        $this->mk = $this->boms->orderLineMaterialKeys($lineIdxs);
        $sources = DB::table('production_plan_source as s')->join('production_plan as pp', 'pp.production_plan_idx', '=', 's.production_plan_idx')
            ->whereIn('s.sales_order_line_idx', $lineIdxs)->where('pp.status', '!=', 'CANCELED')->whereNull('pp.rework_action_idx')
            ->orderBy('pp.start_date')->orderBy('pp.plan_no')
            ->get(['s.sales_order_line_idx', 's.qty', 'pp.production_plan_idx', 'pp.plan_no', 'pp.start_date', 'pp.end_date']);
        $directed = $this->planService->directedBySource($sources->pluck('production_plan_idx')->unique()->values()->all());
        $this->plans = $sources->map(fn ($s) => [
            'line'                => (int) $s->sales_order_line_idx,
            'production_plan_idx' => (int) $s->production_plan_idx,
            'plan_no'             => $s->plan_no,
            'start_date'          => substr((string) $s->start_date, 0, 10),
            'end_date'            => substr((string) $s->end_date, 0, 10),
            'remain_qty'          => max(0, round((float) $s->qty - ($directed[$s->production_plan_idx][$s->sales_order_line_idx] ?? 0.0), 6)),
        ])->groupBy('line')->map->values()->all();
    }

    private function toRow(object $r): array {
        $id     = (int) $r->sales_order_line_idx;
        $open   = $r->status === 'CONFIRMED' && $r->line_status === 'OPEN';
        $remain = max(0, round((float) $r->remain_qty, 6));
        $used   = (float) $r->qty - (float) $r->remain_qty;
        return [
            'sales_order_line_idx' => $id,
            'sales_order_idx'      => (int) $r->sales_order_idx,
            'order_no'             => $r->order_no,
            'line_no'              => (int) $r->line_no,
            'is_repair'            => $r->order_type === SalesOrder::TYPE_REPAIR,
            'order_date'           => $r->order_date ? substr((string) $r->order_date, 0, 10) : null,
            'due_date'             => $r->due_date ? substr((string) $r->due_date, 0, 10) : null,
            'partner_name'         => $r->partner_name,
            'item_idx'             => (int) $r->item_idx,
            'item_code'            => $r->item_code,
            'item_name'            => $r->item_name,
            'item_spec'            => $r->spec,
            'item_material'        => $r->material,
            'spec_unit'            => $r->spec_unit,
            'order_qty'            => (float) $r->qty,
            'planned_qty'          => (float) $r->planned_qty,
            'directed_qty'         => (float) $r->directed_qty,
            'remain_qty'           => $remain,
            'can_pick'             => $open && $remain > 0,
            // NONE 미계획 · 미지시 / PART 일부 / DONE 완료 / CLOSED 남은 채 마감된 줄
            'state'                => $remain <= 0 ? 'DONE' : (!$open ? 'CLOSED' : ($used > self::EPS ? 'PART' : 'NONE')),
            'plan_nos'             => collect($this->plans[$id] ?? [])->pluck('plan_no')->implode(', '),
            'plans'                => collect($this->plans[$id] ?? [])->where('remain_qty', '>', 0)->values(),   // 지시할 수량이 남은 계획
            'routing_key'          => $this->pk[$id] ?? '',
            'material_key'         => $this->mk[$id] ?? '',
            'line_locked'          => (float) $r->directed_qty > 0,
        ];
    }
}
