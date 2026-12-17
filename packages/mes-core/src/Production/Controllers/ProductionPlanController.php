<?php

namespace MesCore\Production\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use MesCore\Config\Services\BomService;
use MesCore\Config\Services\RoutingService;
use MesCore\Http\Concerns\SearchesKeyword;
use MesCore\Http\Controller;
use MesCore\Menu\Services\MenuPermissionService;
use MesCore\Order\Models\SalesOrderLine;
use MesCore\Order\Services\SalesOrderService;
use MesCore\Production\Models\ProductionPlan;
use MesCore\Production\Models\ProductionPlanSource;
use MesCore\Production\Models\WorkOrder;
use MesCore\Production\Models\WorkOrderSheet;
use MesCore\Production\Services\OpResultService;
use MesCore\Production\Services\ProductionPlanService;

// 생산계획관리 ( Production/ProductionPlan ) — 월 달력 · 목록 · 등록 · 끌어 옮기기 · 작업지시 ( docs/생산계획-설계.md )
//   계획 하나 = 품목 하나 · 기간 · 수주 줄 여럿( sources ) — 수주 없이 품목으로 잡은 계획은 sources 가 없다 ( 12-08 )
class ProductionPlanController extends Controller {
    use SearchesKeyword;

    private const LIMIT = 1000;
    private const WITH  = ['item:item_idx,item_code,item_name,spec,spec_unit', 'sources.salesOrderLine.order.partner:partner_idx,partner_name', 'sources.salesOrderLine.item:item_idx,item_code,item_name,spec,spec_unit'];

    public function __construct(
        private ProductionPlanService $plans,
        private RoutingService $routings,
        private BomService $boms,
    ) {}

    // 기간에 걸친 계획 ( 달력 : 그 달 6주 · 목록 : 같은 기간 )
    public function list(Request $request, MenuPermissionService $permissions) {
        $v = $request->validate([
            'from'    => 'required|date_format:Y-m-d',
            'to'      => 'required|date_format:Y-m-d',   // after_or_equal:from 은 'from' 을 날짜로 먼저 읽다 Carbon 경고를 남긴다 → 아래에서 직접
            'keyword' => 'nullable|string|max:100',
            'status'  => 'nullable|in:PLANNED,PARTIAL,DIRECTED,CANCELED,OPEN',
        ]);
        if ($v['to'] < $v['from']) {
            throw ValidationException::withMessages(['to' => ['종료일이 시작일보다 앞입니다.']]);
        }
        $query = ProductionPlan::with(self::WITH)
            ->where('start_date', '<=', $v['to'])->where('end_date', '>=', $v['from'])
            ->when(($v['status'] ?? '') === 'CANCELED', fn ($q) => $q->where('status', 'CANCELED'), fn ($q) => $q->where('status', '!=', 'CANCELED'));
        // 검색 조건 ( 화면 SEARCH_FIELDS 와 같은 키 — 통합검색은 전부 OR )
        $this->applyKeyword($query, $v['keyword'] ?? null, $this->planKeywords());
        $rows = $query->orderBy('start_date')->orderBy('plan_no')->limit(self::LIMIT)->get();

        $out = $this->rows($rows);
        if (in_array($v['status'] ?? '', ['PLANNED', 'PARTIAL', 'DIRECTED'], true)) {
            $out = $out->where('display_status', $v['status']);
        } elseif (($v['status'] ?? '') === 'OPEN') {
            $out = $out->whereIn('display_status', ['PLANNED', 'PARTIAL']);
        }
        // 같은 기간의 작업지시서 ( 달력에 같이 — 11-23 · 작업지시 조회 권한이 있을 때만 · 없으면 null )
        $canSeeWo = $permissions->canPageForMe('Production/WorkOrderManage', 'can_read');
        return response()->json([
            'plans'      => $out->values(),
            'sheets'     => $canSeeWo ? $this->sheetsIn($v['from'], $v['to'], $v['keyword'] ?? null) : null,
            // [작업지시] 를 열 수 있는지 ( 작업지시 쓰기 권한 — 저장은 그 화면 권한으로 검사 )
            'can_direct' => $permissions->canPageForMe('Production/WorkOrderManage', 'can_write'),
        ]);
    }

    // 생산계획관리 ( 테이블 ) ( Production/ProductionPlanTable · 12-17 ) — 계획 · 작업지시 품목을 한 줄씩 · 날짜는 화면이 오른쪽으로 나열
    //   계획이 기준 · 지시로 넘어간 계획은 빼고 그 지시를 보인다 — 일부만 지시한 계획은 남은 수량으로 남는다( 나머지도 지시할 수 있게 )
    public function table(Request $request, MenuPermissionService $permissions) {
        $v = $request->validate([
            'from'    => 'required|date_format:Y-m-d',
            'to'      => 'required|date_format:Y-m-d',
            'keyword' => 'nullable|string|max:100',
            'kind'    => 'nullable|in:PLAN,WO',
        ]);
        if ($v['to'] < $v['from']) {
            throw ValidationException::withMessages(['to' => ['종료일이 시작일보다 앞입니다.']]);
        }
        $kind = $v['kind'] ?? '';
        $rows = collect();
        $more = false;

        if ($kind !== 'WO') {
            $query = ProductionPlan::with(self::WITH)->where('status', '!=', 'CANCELED')->where('start_date', '<=', $v['to'])
                ->where('end_date', '>=', $v['from'])
                ->whereRaw("qty > (SELECT COALESCE(SUM(w.target_qty), 0) FROM work_order w WHERE w.production_plan_idx = production_plan.production_plan_idx AND w.status <> 'CANCELED')");
            $this->applyKeyword($query, $v['keyword'] ?? null, $this->planKeywords() + [
                'wo_no' => fn ($q, $kw) => $q->whereHas('workOrders', fn ($o) => $o->where('status', '!=', 'CANCELED')->where('wo_no', 'like', $kw)),
            ]);
            $plans = $query->orderBy('start_date')->orderBy('plan_no')->limit(self::LIMIT + 1)->get();
            $more  = $plans->count() > self::LIMIT;
            $rows  = $rows->concat($this->rows($plans->take(self::LIMIT))->map(fn ($p) => [
                'key'        => 'P' . $p['production_plan_idx'],
                'kind'       => 'PLAN',
                'no'         => $p['plan_no'],
                'production_plan_idx' => $p['production_plan_idx'],
                'status'     => $p['display_status'],
                'finished'   => false,
                'start_date' => $p['start_date'],
                'end_date'   => $p['end_date'],
                'due_date'   => $p['sources']->pluck('due_date')->filter()->min(),
                'partner'    => $p['partner_summary'],
                'order_no'   => $p['order_summary'],
                'item_code'  => $p['item_code'],
                'item_name'  => $p['item_name'],
                'item_spec'  => $p['item_spec'],
                'spec_unit'  => $p['spec_unit'],
                'qty'        => $p['remain_qty'],
                'plan'       => $p,   // [작업지시 등록] 에 넘길 계획 ( 달력 · 목록과 같은 모양 )
                'equipment'  => '',
                'op_done'    => null,
                'op_total'   => null,
            ]));
        }

        if ($kind !== 'PLAN') {
            $query = WorkOrder::with([
                    'item:item_idx,item_code,item_name,spec,spec_unit', 'sheet:sheet_idx,sheet_no', 'plan:production_plan_idx,plan_no',
                    'sources.salesOrderLine.order.partner:partner_idx,partner_name', 'ops', 'ops.equipment:equipment_idx,equipment_name',
                ])
                ->where('status', '!=', 'CANCELED')->whereRaw('COALESCE(start_date, due_date) <= ?', [$v['to']])
                ->whereRaw('COALESCE(due_date, start_date) >= ?', [$v['from']]);
            $this->applyKeyword($query, $v['keyword'] ?? null, [
                'plan_no'   => fn ($q, $kw) => $q->whereHas('plan', fn ($p) => $p->where('plan_no', 'like', $kw)),
                'wo_no'     => fn ($q, $kw) => $q->where('wo_no', 'like', $kw),
                'order_no'  => fn ($q, $kw) => $q->whereHas('sources.salesOrderLine.order', fn ($o) => $o->where('order_no', 'like', $kw)),
                'partner'   => fn ($q, $kw) => $q->whereHas('sources.salesOrderLine.order.partner', fn ($p) => $p->where('partner_name', 'like', $kw)),
                'item_code' => fn ($q, $kw) => $q->whereHas('item', fn ($i) => $i->where('item_code', 'like', $kw)),
                'item_name' => fn ($q, $kw) => $q->whereHas('item', fn ($i) => $i->where('item_name', 'like', $kw)),
            ]);
            $wos  = $query->orderByRaw('COALESCE(start_date, due_date)')->orderBy('wo_no')->limit(self::LIMIT + 1)->get();
            $more = $more || $wos->count() > self::LIMIT;
            $rows = $rows->concat($wos->take(self::LIMIT)->map(function (WorkOrder $w) {
                $lines = $w->sources->pluck('salesOrderLine')->filter();
                $start = ($w->start_date ?? $w->due_date)->toDateString();
                $end   = ($w->due_date ?? $w->start_date)->toDateString();
                return [
                    'key'        => 'W' . $w->work_order_idx,
                    'kind'       => 'WO',
                    'no'         => $w->wo_no,
                    'plan_no'    => $w->plan?->plan_no,
                    'sheet_idx'  => $w->sheet_idx,
                    'sheet_no'   => $w->sheet?->sheet_no,
                    'work_order_idx' => $w->work_order_idx,
                    'status'     => $w->status,
                    'finished'   => $w->status === 'DONE',
                    'start_date' => $start,
                    'end_date'   => max($start, $end),
                    'due_date'   => $lines->map(fn ($l) => $l->due_date?->toDateString())->filter()->min(),
                    'partner'    => $this->summary($lines->map(fn ($l) => $l->order?->partner?->partner_name)),
                    'order_no'   => $this->summary($lines->map(fn ($l) => $l->order?->order_no)),
                    'item_code'  => $w->item?->item_code,
                    'item_name'  => $w->item?->item_name,
                    'item_spec'  => $w->item?->spec,
                    'spec_unit'  => $w->item?->spec_unit,
                    'qty'        => (float) $w->target_qty,
                    'equipment'  => $w->ops->map(fn ($o) => $o->equipment?->equipment_name)->filter()->unique()->implode(', '),
                    'op_done'    => $w->ops->where('status', 'DONE')->count(),
                    'op_total'   => $w->ops->count(),
                ];
            }));
        }

        $order = fn ($r) => [$r['start_date'], $r['end_date'], $r['no']];
        $rows  = $rows->sort(fn ($a, $b) => $order($a) <=> $order($b))->values();

        // 줄을 누르면 여는 창은 그 화면( 생산계획 · 작업지시 ) 권한대로
        $can = fn (string $page) => [
            'read'   => $permissions->canPageForMe($page, 'can_read'),
            'write'  => $permissions->canPageForMe($page, 'can_write'),
            'delete' => $permissions->canPageForMe($page, 'can_delete'),
        ];
        return response()->json([
            'rows' => $rows,
            'more' => $more,   // 너무 많아 일부만
            'can'  => ['PLAN' => $can('Production/ProductionPlan'), 'WO' => $can('Production/WorkOrderManage')],
        ]);
    }

    private function summary($names): string {
        $n = $names->filter()->unique()->values();
        return $n->isEmpty() ? '' : $n->first() . ($n->count() > 1 ? ' 외 ' . ($n->count() - 1) : '');
    }

    // 계획 검색 조건 ( 달력 · 목록 · 테이블 )
    private function planKeywords(): array {
        return [
            'plan_no'   => fn ($q, $kw) => $q->where('plan_no', 'like', $kw),
            'order_no'  => fn ($q, $kw) => $q->whereHas('sources.salesOrderLine.order', fn ($s) => $s->where('order_no', 'like', $kw)),
            'partner'   => fn ($q, $kw) => $q->whereHas('sources.salesOrderLine.order.partner', fn ($p) => $p->where('partner_name', 'like', $kw)),
            'item_code' => fn ($q, $kw) => $q->whereHas('item', fn ($i) => $i->where('item_code', 'like', $kw)),
            'item_name' => fn ($q, $kw) => $q->whereHas('item', fn ($i) => $i->where('item_name', 'like', $kw)),
        ];
    }

    public function show(int $planIdx) {
        $p = ProductionPlan::with(self::WITH)->find($planIdx);
        if (!$p) {
            return response()->json(['message' => 'NotFound'], 404);
        }
        return response()->json(['plan' => $this->rows(collect([$p]))->first()]);
    }

    // 계획에 담을 수주 줄 : 확정 수주 · 진행 중 줄 · 계획 안 잡힌 수량 · 공정 · 자재 열쇠( 같은 것끼리만 담는다 )
    public function orderLines(Request $request) {
        $v = $request->validate(['keyword' => 'nullable|string|max:100', 'search_field' => 'nullable|string|max:30', 'item_idx' => 'nullable|integer', 'exclude_plan_idx' => 'nullable|integer']);
        $planned = DB::table('production_plan_source as s')->join('production_plan as p', 'p.production_plan_idx', '=', 's.production_plan_idx')
            ->where('p.status', '!=', 'CANCELED')->whereNull('p.rework_action_idx')   // 부적합품 재생산은 세지 않는다 ( 12-09 )
            ->when($v['exclude_plan_idx'] ?? null, fn ($q, $id) => $q->where('p.production_plan_idx', '!=', $id))
            ->groupBy('s.sales_order_line_idx')->selectRaw('s.sales_order_line_idx, SUM(s.qty) qty')->pluck('qty', 'sales_order_line_idx');

        $lines = SalesOrderLine::with(['order.partner:partner_idx,partner_name', 'item:item_idx,item_code,item_name,spec,spec_unit'])
            ->where('line_status', 'OPEN')
            ->whereHas('order', fn ($q) => $q->where('status', 'CONFIRMED'))
            ->when($v['item_idx'] ?? null, fn ($q, $id) => $q->where('item_idx', $id))
            // 검색 조건 ( 12-02 · 조건 + 검색어 — KeywordField )
            ->tap(fn ($q) => $this->applyKeyword($q, $v['keyword'] ?? null, [
                'order_no'     => fn ($q, $kw) => $q->whereHas('order', fn ($s) => $s->where('order_no', 'like', $kw)),
                'partner_name' => fn ($q, $kw) => $q->whereHas('order.partner', fn ($p) => $p->where('partner_name', 'like', $kw)),
                'item_code'    => fn ($q, $kw) => $q->whereHas('item', fn ($i) => $i->where('item_code', 'like', $kw)),
                'item_name'    => fn ($q, $kw) => $q->whereHas('item', fn ($i) => $i->where('item_name', 'like', $kw)),
            ]))
            ->orderBy('due_date')->limit(300)->get();

        $idxs = $lines->pluck('sales_order_line_idx')->all();
        $pk   = $this->routings->orderLineProcessKeys($idxs);
        $mk   = $this->boms->orderLineMaterialKeys($idxs);
        $rows = $lines->map(function (SalesOrderLine $l) use ($planned, $pk, $mk) {
            $plannedQty = (float) ($planned[$l->sales_order_line_idx] ?? 0);
            return $this->lineRow($l) + [
                'planned_qty'  => $plannedQty,
                'remain_qty'   => max(0, round((float) $l->qty - $plannedQty, 6)),
                'routing_key'  => $pk[$l->sales_order_line_idx] ?? '',
                'material_key' => $mk[$l->sales_order_line_idx] ?? '',
            ];
        })->filter(fn ($r) => $r['remain_qty'] > 0);
        return response()->json(['lines' => $rows->values()]);
    }

    public function save(Request $request) {
        $data = $request->validate([
            'production_plan_idx'            => 'nullable|integer',
            'sources'                        => 'required|array|min:1|max:100',
            'sources.*.sales_order_line_idx' => 'nullable|integer|required_without:sources.*.item_idx',
            'sources.*.item_idx'             => 'nullable|integer',   // 수주 없이 품목으로 ( 12-08 )
            'sources.*.qty'                  => 'required|numeric|gt:0|max:999999999999',
            'start_date'                     => 'required|date_format:Y-m-d',
            'end_date'                       => 'required|date_format:Y-m-d',
            'remark'                         => 'nullable|string|max:200',
            'rework'                         => 'nullable|array',   // 부적합품 처리에서 만드는 계획 ( 12-09 · 새로 생산만 )
            'rework.defect_idx'              => 'required_with:rework|integer',
            'rework.action'                  => 'required_with:rework|in:REMAKE',
        ], [
            'sources.required' => '수주 품목이나 품목을 하나 이상 담으세요.',
            'sources.min'      => '수주 품목이나 품목을 하나 이상 담으세요.',
            'sources.*.sales_order_line_idx.required_without' => '수주 품목이나 품목을 고르세요.',
            'sources.*.qty.gt' => '담을 수량은 0보다 커야 합니다.',
        ], ['sources.*.sales_order_line_idx' => '수주 품목', 'sources.*.item_idx' => '품목', 'sources.*.qty' => '담을 수량', 'start_date' => '시작일', 'end_date' => '완료 예정일', 'remark' => '비고']);
        ksort($data['sources']);   // 줄마다 있는 칸이 달라( 수주 · 품목 ) 검사를 거치며 순서가 바뀐다 → 화면 순서로 ( 오류 줄 번호 )
        $plan = null;
        if (!empty($data['production_plan_idx'])) {
            $plan = ProductionPlan::find($data['production_plan_idx']);
            if (!$plan) {
                return response()->json(['message' => 'NotFound'], 404);
            }
        }
        if ($plan) {
            [$saved, $warnings] = $this->plans->save($data, $plan);
            $savedList = [$saved];
        } else {
            // 새 계획 : 여러 품목이면 품목 · 공정 · 자재별로 나눠 여러 건 ( 12-03 · saveMany )
            [$savedList, $warnings] = $this->plans->saveMany($data);
        }
        $rows = $this->rows(collect($savedList)->each->load(self::WITH))->values();
        return response()->json(['message' => 'Success', 'warnings' => $warnings, 'plan' => $rows->first(), 'plans' => $rows]);
    }

    // 달력에서 끌어 옮기기
    public function move(Request $request) {
        $v = $request->validate([
            'production_plan_idx' => 'required|integer',
            'start_date'          => 'required|date_format:Y-m-d',
            'end_date'            => 'required|date_format:Y-m-d',
        ]);
        $plan = ProductionPlan::find($v['production_plan_idx']);
        if (!$plan) {
            return response()->json(['message' => 'NotFound'], 404);
        }
        $this->plans->move($plan, $v['start_date'], $v['end_date']);
        return response()->json(['message' => 'Success']);
    }

    // 삭제 ( 작업지시가 있었으면 취소 ) — 여럿 · 하나라도 막히면 전부 되돌림
    public function delete(Request $request) {
        $v = $request->validate(['production_plan_idxs' => 'required|array|min:1|max:500', 'production_plan_idxs.*' => 'integer']);
        $plans  = ProductionPlan::whereIn('production_plan_idx', $v['production_plan_idxs'])->get();
        $result = ['deleted' => 0, 'canceled' => 0];
        DB::transaction(function () use ($plans, &$result) {
            foreach ($plans as $p) {
                $result[$this->plans->delete($p)]++;
            }
        });
        return response()->json(['message' => 'Success'] + $result);
    }

    // [공정] · [자재] : 담긴 수주 줄의 공정 · 자재 ( 첫 줄을 보여 준다 — 담긴 줄은 모두 같다 ) · 잠김 = 담긴 줄 중 하나라도 작업지시
    public function lineSetup(int $lineIdx, Request $request, MenuPermissionService $permissions) {
        $line = SalesOrderLine::find($lineIdx);
        if (!$line) {
            return response()->json(['message' => 'NotFound'], 404);
        }
        $others  = array_map('intval', (array) $request->query('with', []));
        $locked  = SalesOrderLine::whereIn('sales_order_line_idx', array_merge([$lineIdx], $others))->get()->contains(fn ($l) => $l->directedQty() > 0);
        $routing = $this->routings->orderLineRouting($lineIdx);
        $bom     = $this->boms->orderLineBom($lineIdx);
        return response()->json([
            'routing'         => ['lines' => $routing ? $this->routings->linesPayload($routing) : [], 'modified' => $routing ? $this->routings->differsFromBase($routing) : false, 'locked' => $locked],
            'material'        => ['lines' => $bom ? $this->boms->linesPayload($bom) : [], 'modified' => $bom ? $this->boms->differsFromBase($bom) : false, 'locked' => $locked],
            'processes'       => $this->routings->processOptions(),
            'can_create_item' => $permissions->canPageForMe('Config/ItemManage', 'can_write'),
        ]);
    }

    // 담긴 수주 줄 전부에 같은 공정 · 자재 ( 하나라도 막히면 전부 되돌림 — 작업지시가 생긴 줄은 잠김 )
    public function saveLineSetup(Request $request, SalesOrderService $orders) {
        $rules = ['sales_order_line_idxs' => 'required|array|min:1|max:100', 'sales_order_line_idxs.*' => 'integer',
                  'routing_lines' => 'nullable|array|max:100', 'material_lines' => 'nullable|array|max:100']
            + RoutingService::lineRules('routing_lines')
            + array_diff_key(BomService::lineRules('material_lines'), ['material_lines.*.routing_line_idx' => 1])
            + ['material_lines.*.routing_seq' => 'nullable|integer|min:1|max:100', 'material_lines.*.source_bom_line_idx' => 'nullable|integer',
               'material_lines.*.item_bom_target' => ['nullable', 'regex:/^(NEW_LINE|\d+)$/']];
        $v     = $request->validate($rules, BomService::lineMessages('material_lines'), BomService::lineAttributes('material_lines'));
        $ids   = array_values(array_unique(array_map('intval', $v['sales_order_line_idxs'])));
        $lines = SalesOrderLine::whereIn('sales_order_line_idx', $ids)->get()->sortBy(fn ($l) => array_search($l->sales_order_line_idx, $ids))->values();
        if ($lines->count() !== count($ids)) {
            return response()->json(['message' => 'NotFound'], 404);
        }
        $routing  = $request->has('routing_lines') ? ($v['routing_lines'] ?? []) : null;
        $material = $request->has('material_lines') ? ($v['material_lines'] ?? []) : null;
        $warnings = [];
        DB::transaction(function () use ($lines, $orders, $routing, $material, &$warnings) {
            foreach ($lines as $n => $line) {
                // 첫 줄의 자재 줄 IDX 는 다른 수주 줄에서는 새 줄로 ( 줄마다 자기 수주 자재 )
                $mat = ($material !== null && $n > 0) ? array_map(fn ($r) => array_merge($r, ['bom_line_idx' => null]), $material) : $material;
                $warnings = array_merge($warnings, $orders->saveLineSetup($line, $routing, $mat));
            }
        });
        return response()->json(['message' => 'Success', 'warnings' => array_values(array_unique($warnings))]);
    }

    // ---- 내부 ----

    private function lineRow(?SalesOrderLine $l): array {
        if (!$l) {
            return [];
        }
        return [
            'sales_order_line_idx' => $l->sales_order_line_idx,
            'sales_order_idx'      => $l->sales_order_idx,
            'order_no'             => $l->order?->order_no,
            'is_repair'            => $l->order?->isRepair() ?? false,   // 현물수정 ( 12-09 )
            'line_no'              => $l->line_no,
            'partner_name'         => $l->order?->partner?->partner_name,
            'due_date'             => $l->due_date?->toDateString(),
            'order_qty'            => (float) $l->qty,
            'item_idx'             => $l->item_idx,
            'item_code'            => $l->item?->item_code,
            'item_name'            => $l->item?->item_name,
            'item_spec'            => $l->item?->spec,
            'spec_unit'            => $l->item?->spec_unit,
            'line_locked'          => $l->directedQty() > 0,
        ];
    }

    // 기간에 걸친 작업지시서 ( 취소 제외 · 착수 예정일 ~ 생산 기한 — 기한이 없으면 착수일 하루 )
    //   검색어는 계획과 같은 조건 키로 그 지시서의 품목 줄을 찾는다 · 진척 = 생산 입고 ÷ 지시 수량 ( 생산실적현황 일정 탭과 같은 기준 )
    private function sheetsIn(string $from, string $to, ?string $keyword): array {
        $query = WorkOrderSheet::query()
            ->with(['lines' => fn ($q) => $q->where('status', '!=', 'CANCELED')->orderBy('line_no')->with('item:item_idx,item_code,item_name,spec_unit')])
            ->where('status', '!=', 'CANCELED')->whereNotNull('start_date')
            ->where('start_date', '<=', $to)->whereRaw('COALESCE(due_date, start_date) >= ?', [$from]);
        $lines = fn ($q, \Closure $fn) => $q->whereHas('lines', fn ($l) => $l->where('status', '!=', 'CANCELED')->where($fn));
        $this->applyKeyword($query, $keyword, [
            'plan_no'   => fn ($q, $kw) => $lines($q, fn ($l) => $l->whereHas('plan', fn ($p) => $p->where('plan_no', 'like', $kw))),
            'order_no'  => fn ($q, $kw) => $lines($q, fn ($l) => $l->whereHas('sources.salesOrderLine.order', fn ($o) => $o->where('order_no', 'like', $kw))),
            'partner'   => fn ($q, $kw) => $lines($q, fn ($l) => $l->whereHas('sources.salesOrderLine.order.partner', fn ($o) => $o->where('partner_name', 'like', $kw))),
            'item_code' => fn ($q, $kw) => $lines($q, fn ($l) => $l->whereHas('item', fn ($i) => $i->where('item_code', 'like', $kw))),
            'item_name' => fn ($q, $kw) => $lines($q, fn ($l) => $l->whereHas('item', fn ($i) => $i->where('item_name', 'like', $kw))),
        ]);
        $sheets = $query->orderBy('start_date')->orderBy('sheet_no')->limit(self::LIMIT)->get()->filter(fn ($s) => $s->lines->isNotEmpty());

        $woIds    = $sheets->flatMap(fn ($s) => $s->lines->pluck('work_order_idx'))->all();
        $received = $woIds ? DB::table('stock_txn_line as l')->join('stock_txn as x', 'x.stock_txn_idx', '=', 'l.stock_txn_idx')
            ->where('x.txn_type', OpResultService::TXN_TYPE)->where('l.line_status', 'DONE')->whereIn('l.work_order_idx', $woIds)
            ->groupBy('l.work_order_idx')->selectRaw('l.work_order_idx, SUM(l.qty) as n')->pluck('n', 'work_order_idx') : collect();

        return $sheets->map(function (WorkOrderSheet $s) use ($received) {
            $rows = $s->lines->map(fn ($w) => [
                'wo_no'        => $w->wo_no,
                'item_code'    => $w->item?->item_code,
                'item_name'    => $w->item?->item_name,
                'spec_unit'    => $w->item?->spec_unit,
                'status'       => $w->status,
                'target_qty'   => (float) $w->target_qty,
                'received_qty' => (float) ($received[$w->work_order_idx] ?? 0),
            ])->values();
            $target = $rows->sum('target_qty');
            $done   = $rows->sum(fn ($r) => min($r['received_qty'], $r['target_qty']));
            $start  = $s->start_date->toDateString();
            $due    = $s->due_date?->toDateString();
            return [
                'sheet_idx'  => $s->sheet_idx,
                'sheet_no'   => $s->sheet_no,
                'status'     => $s->status,
                'start_date' => $start,
                'end_date'   => $due && $due >= $start ? $due : $start,   // 달력 막대 끝 ( 계획과 같은 키 )
                'due_date'   => $due,
                'progress'   => $target > 0 ? round($done / $target * 100) : 0,
                'plan_idxs'  => $s->lines->pluck('production_plan_idx')->filter()->unique()->values(),
                'lines'      => $rows,
            ];
        })->values()->all();
    }

    private function rows($plans) {
        $ids      = $plans->pluck('production_plan_idx')->all();
        $directed = $ids ? DB::table('work_order')->whereIn('production_plan_idx', $ids)->where('status', '!=', 'CANCELED')
            ->groupBy('production_plan_idx')->selectRaw('production_plan_idx, SUM(target_qty) qty')->pluck('qty', 'production_plan_idx') : collect();
        $bySource = $this->plans->directedBySource($ids);

        return $plans->map(function (ProductionPlan $p) use ($directed, $bySource) {
            $d       = (float) ($directed[$p->production_plan_idx] ?? 0);
            $sources = $p->sources->map(function (ProductionPlanSource $s) use ($p, $bySource) {
                $dq = $bySource[$p->production_plan_idx][$s->sales_order_line_idx] ?? 0.0;
                return $this->lineRow($s->salesOrderLine) + [
                    'qty'          => (float) $s->qty,
                    'directed_qty' => $dq,
                    'remain_qty'   => max(0, round((float) $s->qty - $dq, 6)),
                ];
            })->values();
            $orderNos = $sources->pluck('order_no')->filter()->unique()->values();
            $partners = $sources->pluck('partner_name')->filter()->unique()->values();
            return [
                'production_plan_idx' => $p->production_plan_idx,
                'plan_no'             => $p->plan_no,
                'qty'                 => (float) $p->qty,
                'start_date'          => $p->start_date?->toDateString(),
                'end_date'            => $p->end_date?->toDateString(),
                'status'              => $p->status,
                'display_status'      => $p->displayStatus($d),
                'directed_qty'        => $d,
                'remain_qty'          => max(0, round((float) $p->qty - $d, 6)),
                'remark'              => $p->remark,
                'is_rework'           => (bool) $p->rework_action_idx,   // 부적합품 재생산 ( 12-09 )
                'item_idx'            => $p->item_idx,
                'item_code'           => $p->item?->item_code,
                'item_name'           => $p->item?->item_name,
                'item_spec'           => $p->item?->spec,
                'spec_unit'           => $p->item?->spec_unit,
                'sources'             => $sources,
                // 요약 ( 달력 막대 · 목록 ) — 여럿이면 "외 n"
                'order_summary'       => $orderNos->isEmpty() ? '' : $orderNos->first() . ($orderNos->count() > 1 ? ' 외 ' . ($orderNos->count() - 1) : ''),
                'partner_summary'     => $partners->isEmpty() ? '' : $partners->first() . ($partners->count() > 1 ? ' 외 ' . ($partners->count() - 1) : ''),
                'line_locked'         => $sources->contains(fn ($s) => $s['line_locked']),
            ];
        });
    }
}
