<?php

namespace MesCore\Order\Controllers;

use MesCore\Http\Controller;
use MesCore\Http\Concerns\SearchesKeyword;
use MesCore\Http\Concerns\RespondsWithList;
use MesCore\Config\Models\Item;
use MesCore\Config\Models\Partner;
use MesCore\Order\Models\SalesOrder;
use MesCore\Order\Models\SalesOrderLine;
use MesCore\Order\Services\SalesOrderService;
use MesCore\Config\Services\RoutingService;
use MesCore\Config\Services\BomService;
use MesCore\Menu\Services\MenuPermissionService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

// 수주관리 ( SAL-01 목록 · SAL-02 등록 / 수정 ) — docs/screens/30-수주.md
//   목록은 서버 페이징 ( RespondsWithList ). 한 행 = 수주 한 건 + 줄( _children — 화면의 트리 )
//   저장 · 채번 · 삭제 규칙은 SalesOrderService
//   줄마다 공정( 수주 라우팅 ③ ) — 품목 라우팅을 복사해 이 수주에 맞게 고친다 · 작업지시가 생기면 잠김 ( docs/라우팅-3단계-설계.md )
//   [+ 새 품목] : 품목관리 등록 창을 그대로 연다 ( 품목관리 쓰기 권한 )
//   줄마다 자재( 수주 자재 — 품목 BOM + 대체 자재 복사 ) — 공정과 같은 잠금 · 이력 ( docs/대체자재-수주자재-설계.md )
class SalesOrderController extends Controller {
    use SearchesKeyword;
    use RespondsWithList;

    private const ATTRIBUTES = [
        'order_date'           => '수주일',
        'partner_idx'          => '고객사',
        'order_name'           => '프로젝트명',
        'customer_po_no'       => '고객 발주번호',
        'manager_name'         => '담당자',
        'status'               => '상태',
        'remark'               => '비고',
        'lines'                => '품목',
        'lines.*.item_idx'     => '품목',
        'lines.*.qty'          => '수량',
        'lines.*.unit_price'   => '단가',
        'lines.*.due_date'     => '납품일',
        'lines.*.remark'       => '비고',
    ];

    // 목록 정렬 허용 ( 화면 열 이름 → 쿼리 별칭과 같다 )
    private const SORTABLE = ['order_no', 'order_date', 'partner_name', 'next_due_date', 'total_amount'];

    // 품목 · 규격 · 재질 열 정렬 = 목록에 보이는 대표 품목( 첫 줄 )의 값 ( 11-25 )
    protected function sortable(): array {   // 수주 금액관리( SalesAmountController )도 쓴다
        return self::SORTABLE + [
            'item_summary'  => $this->firstLineItem('item_code'),
            'item_spec'     => $this->firstLineItem('spec'),
            'item_material' => $this->firstLineItem('material'),
        ];
    }

    private function firstLineItem(string $col) {
        return DB::table('sales_order_line as fl')
            ->join('item as fi', 'fi.item_idx', '=', 'fl.item_idx')
            ->whereColumn('fl.sales_order_idx', 'sales_order.sales_order_idx')
            ->orderBy('fl.line_no')
            ->limit(1)
            ->select("fi.{$col}");
    }

    public function __construct(private SalesOrderService $orders, private RoutingService $routings, private BomService $boms) {}

    // 목록 : 기간( 수주일 / 납품일 ) + 검색어( 수주번호 · 수주명 · 고객 발주번호 · 품번 · 품명 ) + 고객사 + 상태
    public function list(Request $request) {
        $v = $request->validate([
            'date_basis'  => 'nullable|in:order_date,due_date',
            'from'        => 'nullable|date_format:Y-m-d',
            'to'          => 'nullable|date_format:Y-m-d|after_or_equal:from',
            'keyword'     => 'nullable|string|max:100',
            'partner_idx' => 'nullable|integer',
            'status'      => ['nullable', Rule::in(array_merge(['OPEN'], array_keys(SalesOrder::STATUSES)))],
        ], [], ['from' => '시작일', 'to' => '종료일']);

        $query = SalesOrder::normal()   // 현물수정은 현물수정관리에서 ( 12-09 )
            ->select('sales_order.*')
            ->addSelect([
                'partner_name'  => Partner::select('partner_name')->whereColumn('partner.partner_idx', 'sales_order.partner_idx'),
                // 아직 다 나가지 않은 줄 중 가장 이른 납품일
                'next_due_date' => SalesOrderLine::selectRaw('MIN(due_date)')
                    ->whereColumn('sales_order_line.sales_order_idx', 'sales_order.sales_order_idx')
                    ->where('line_status', 'OPEN'),
            ])
            ->with(['lines.item:item_idx,item_code,item_name,spec,material,item_kind,spec_unit'])
            ->orderByDesc('order_date')
            ->orderByDesc('order_no');

        $this->applyFilters($query, $v);

        return $this->listResponse($request, $query, $this->sortable(), 'orders', fn (SalesOrder $o) => $this->toRow($o));
    }

    public function show(int $orderIdx) {
        $order = SalesOrder::normal()->with(['partner', 'lines.item'])->find($orderIdx);
        if (!$order) {
            return response()->json(['message' => 'NotFound'], 404);
        }
        return response()->json(['order' => $this->toForm($order)]);
    }

    // 등록 · 수정 모달용 선택지 : 고객사( 고객사 구분 · 사용 중 ) + 품목( 제품 대분류 · 사용 중 )
    //   수정 화면의 기존 값이 목록에서 빠졌으면( 미사용으로 내림 ) 화면이 그 값만 덧붙여 보여 준다
    public function formData(MenuPermissionService $permissions, \MesCore\Basic\Services\PolicyService $policy) {
        $partners = Partner::where('is_customer', 'Y')->where('is_use', 'Y')
            ->orderBy('partner_name')
            ->forPicker()->get();

        // 품목 선택지는 보내지 않는다 — 화면의 ItemPicker 가 공용 검색( common.items.search )에서 30개씩
        return response()->json([
            'partners'        => $partners,
            'today'           => now()->toDateString(),
            'processes'       => $this->routings->processOptions(),   // 줄 공정 편집기
            'can_create_item' => $permissions->canPageForMe('Config/ItemManage', 'can_write'),
            'default_status'  => $policy->get('order.default_status') ?? 'CONFIRMED',   // 새 수주의 처음 상태 ( 시스템 설정 > 수주 · 12-21 )
            'approval_required' => app(\MesCore\Approval\Services\ApprovalService::class)->required(\MesCore\Order\Services\SalesOrderService::APPROVAL),   // 12-21 · 확정은 결재로 ( 기본 상태보다 우선 )
        ]);
    }

    // 줄의 품목을 고르면 : 그 품목의 활성 BOM 을 "복사할 새 줄"로 ( 수주 자재의 처음 값 · 대체 자재 포함 )
    //   투입 지점은 routing_source_line_idx( 품목 공정 줄 ) — 화면이 수주 공정 줄에 잇는다
    public function itemBom(int $itemIdx) {
        $base = $this->boms->activeItemBom($itemIdx);
        return response()->json(['lines' => $base ? $this->boms->copyRows($base) : []]);
    }

    // 줄의 품목을 고르면 : 그 품목의 품목 라우팅( ② )을 "복사할 새 줄"로 ( 수주 공정의 처음 값 )
    public function itemRouting(int $itemIdx) {
        $base = $this->routings->itemRoutingOf($itemIdx);
        return response()->json(['lines' => $base ? $this->routings->copyRows($base) : []]);
    }

    public function save(Request $request) {
        $idx   = $request->input('sales_order_idx');
        $order = $idx ? SalesOrder::normal()->find($idx) : null;
        if ($idx && !$order) {
            return response()->json(['message' => 'NotFound'], 404);
        }
        if ($order && !in_array($order->status, SalesOrder::EDITABLE_STATUSES, true)) {
            throw ValidationException::withMessages(['status' => [
                SalesOrder::STATUSES[$order->status] . ' 상태의 수주는 고칠 수 없습니다. [다시 열기] 후 고치세요.',
            ]]);
        }

        $data = $request->validate([
            'order_date'                   => 'required|date_format:Y-m-d',
            'partner_idx'                  => 'required|integer',
            'order_name'                   => 'nullable|string|max:100',
            'customer_po_no'               => 'nullable|string|max:50',
            'manager_name'                 => 'nullable|string|max:50',
            'status'                       => ['required', Rule::in(SalesOrder::EDITABLE_STATUSES)],
            'remark'                       => 'nullable|string|max:2000',
            'lines'                        => 'required|array|min:1|max:200',
            'lines.*.sales_order_line_idx' => 'nullable|integer',
            'lines.*.item_idx'             => 'required|integer',
            'lines.*.qty'                  => 'required|numeric|gt:0|max:999999999999',
            'lines.*.unit_price'           => 'nullable|numeric|min:0|max:9999999999999',
            'lines.*.due_date'             => 'required|date_format:Y-m-d',
            'lines.*.remark'               => 'nullable|string|max:200',
            'lines.*.drawing_version_idx'  => 'nullable|integer',   // 도면 버전 ( 12-01 · 비우면 최신 )
            // 줄 공정( ③ ) — 보내지 않으면( null ) 그대로
            'lines.*.routing_lines'        => 'nullable|array|max:100',
        ] + RoutingService::lineRules('lines.*.routing_lines') + $this->materialRules(), [
            'lines.required' => '품목을 하나 이상 넣으세요.',
            'lines.min'      => '품목을 하나 이상 넣으세요.',
            'lines.*.qty.gt' => '수량은 0보다 커야 합니다.',
        ] + BomService::lineMessages('lines.*.material_lines'), self::ATTRIBUTES + RoutingService::lineAttributes('lines.*.routing_lines') + BomService::lineAttributes('lines.*.material_lines'));

        try {
            [$saved, $warnings] = $this->orders->save($data, $order);
        } catch (ValidationException $e) {
            throw $e;
        } catch (\Throwable $e) {
            Log::error('수주 저장 실패 : ' . $e->getMessage());
            return response()->json(['message' => 'Failed'], 500);
        }

        return response()->json([
            'message'  => 'Success',
            'warnings' => $warnings,
            'order'    => $this->toForm($saved),
        ]);
    }

    // 선택 삭제 : 아래 단계가 없으면 지우고, 있으면 취소 ( §6 )
    public function delete(Request $request) {
        $v = $request->validate([
            'sales_order_idxs'   => 'required|array|min:1|max:500',
            'sales_order_idxs.*' => 'integer',
        ]);

        $orders = SalesOrder::normal()->with('lines')->whereIn('sales_order_idx', $v['sales_order_idxs'])->get();
        if ($orders->isEmpty()) {
            return response()->json(['message' => 'NotFound'], 404);
        }

        $result = ['deleted' => 0, 'canceled' => 0];
        try {
            DB::transaction(function () use ($orders, &$result) {
                foreach ($orders as $order) {
                    $result[$this->orders->delete($order)]++;
                }
            });
        } catch (\Throwable $e) {
            Log::error('수주 삭제 실패 : ' . $e->getMessage());
            return response()->json(['message' => 'Failed'], 500);
        }

        return response()->json(['message' => 'Success'] + $result);
    }

    // ---- 전자결재 ( 12-21 · A안 — 승인 = 확정 · OrderApprovalGate ) — 승인 · 반려는 결재함( approval.box.* ) ----

    public function requestApproval(Request $request, \MesCore\Approval\Services\OrderApprovalGate $gate) {
        $v = $request->validate(['sales_order_idx' => 'required|integer', 'comment' => 'nullable|string|max:500'], [], ['comment' => '상신 의견']);
        $order = SalesOrder::normal()->findOrFail($v['sales_order_idx']);
        $gate->request(\MesCore\Order\Services\SalesOrderService::APPROVAL, $order, $v['comment'] ?? null);
        return response()->json(['message' => 'Success', 'order' => $this->toForm($order->fresh(['partner', 'lines.item']))]);
    }

    public function recallApproval(Request $request, \MesCore\Approval\Services\OrderApprovalGate $gate) {
        $order = SalesOrder::normal()->findOrFail($request->validate(['sales_order_idx' => 'required|integer'])['sales_order_idx']);
        $gate->recall($order);
        return response()->json(['message' => 'Success', 'order' => $this->toForm($order->fresh(['partner', 'lines.item']))]);
    }

    // 상태 바꾸기 : 마감( CLOSED ) · 다시 열기( CONFIRMED )
    public function status(Request $request) {
        $v = $request->validate([
            'sales_order_idxs'   => 'required|array|min:1|max:500',
            'sales_order_idxs.*' => 'integer',
            'status'             => 'required|in:CLOSED,CONFIRMED',
        ]);

        $orders = SalesOrder::normal()->whereIn('sales_order_idx', $v['sales_order_idxs'])->get();
        if ($orders->isEmpty()) {
            return response()->json(['message' => 'NotFound'], 404);
        }

        DB::transaction(function () use ($orders, $v) {
            foreach ($orders as $order) {
                $this->orders->changeStatus($order, $v['status']);
            }
        });

        return response()->json(['message' => 'Success', 'changed' => $orders->count()]);
    }

    // 날짜만 고치기 ( 완료 수주의 [수정] · 11-25 ) — 수주일 order_date · 줄 납품일 due_{줄 IDX}. 상태 · 번호 · 수량은 그대로
    public function editDate(Request $request) {
        $v     = $request->validate(['sales_order_idx' => 'required|integer']);
        $order = SalesOrder::normal()->find($v['sales_order_idx']);
        if (!$order) {
            return response()->json(['message' => 'NotFound'], 404);
        }

        $warnings = $this->orders->editDates($order, $request->except('sales_order_idx'));

        return response()->json([
            'message'  => '날짜를 고쳤습니다.',
            'warnings' => $warnings,
            'order'    => $this->toForm($order->fresh(['partner', 'lines.item'])),
        ]);
    }

    // ---- 목록 ----

    protected function applyFilters(Builder $query, array $v): void {   // 수주 금액관리도 쓴다
        $from = $v['from'] ?? null;
        $to   = $v['to'] ?? null;
        if ($from || $to) {
            if (($v['date_basis'] ?? 'order_date') === 'due_date') {
                // 납품일 : 기간 안에 납품일이 있는 줄이 하나라도 있는 수주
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

        $status = $v['status'] ?? null;
        if ($status === 'OPEN') {
            $query->whereIn('status', ['DRAFT', 'CONFIRMED']);   // 진행 중
        } elseif ($status) {
            $query->where('status', $status);
        }
    }

    // 목록 한 행 = 머리 + 줄( _children ). 줄은 트리의 아래 행으로 그린다
    private function toRow(SalesOrder $o): array {
        $drawings = $this->drawingsOf($o->lines);
        $lines = $o->lines;
        $first = $lines->first();
        $units = $lines->map(fn ($l) => $l->item?->spec_unit)->unique();

        return [
            'sales_order_idx' => $o->sales_order_idx,
            'order_no'        => $o->order_no,
            'order_date'      => $o->order_date?->toDateString(),
            'partner_idx'     => $o->partner_idx,
            'partner_name'    => $o->partner_name,
            'order_name'      => $o->order_name,
            'customer_po_no'  => $o->customer_po_no,
            'manager_name'    => $o->manager_name,
            'item_summary'    => $first ? \MesCore\Config\Models\Item::labelOf($first->item, $lines->count() > 1) . ($lines->count() > 1 ? ' 외 ' . ($lines->count() - 1) . '건' : '') : '',
            'total_qty'       => $units->count() === 1 ? (float) $lines->sum('qty') : null,   // 단위가 섞이면 비움
            'total_amount'    => (float) $o->total_amount,
            'next_due_date'   => $o->next_due_date,
            'status'          => $o->status,
            'approval_status' => $o->approval_status,   // 12-21 · 목록 상태 옆 결재 표시
            'line_count'      => $lines->count(),
            '_children'       => $lines->map(fn (SalesOrderLine $l) => [
                'sales_order_idx'      => $o->sales_order_idx,
                'sales_order_line_idx' => $l->sales_order_line_idx,
                'is_line'              => true,
                'order_no'             => $o->order_no,   // 엑셀 펼침용
                'order_date'           => $o->order_date?->toDateString(),
                'partner_name'         => $o->partner_name,
                'order_name'           => $o->order_name,
                'customer_po_no'       => $o->customer_po_no,
                'manager_name'         => $o->manager_name,
                'line_no'              => $l->line_no,
                'drawing_no'           => $drawings[$l->sales_order_line_idx]['drawing_no'] ?? null,   // 도면 버전 ( 12-01 )
                'item_code'            => $l->item?->item_code,
                'item_name'            => $l->item?->item_name,
                'item_spec'            => $l->item?->spec,
                'item_material'        => $l->item?->material,
                'spec_unit'            => $l->item?->spec_unit,
                'qty'                  => (float) $l->qty,
                'unit_price'           => (float) $l->unit_price,
                'amount'               => (float) $l->amount,
                'due_date'             => $l->due_date?->toDateString(),
                'remark'               => $l->remark,
                'line_status'          => $l->line_status,
                'status'               => $o->status,
            ])->values()->all(),
        ];
    }

    // 줄 자재 검증 — BOM 줄 규칙에서 투입 지점만 수주 공정의 순서( routing_seq )로
    private function materialRules(): array {
        $rules = BomService::lineRules('lines.*.material_lines');
        unset($rules['lines.*.material_lines.*.routing_line_idx']);
        return ['lines.*.material_lines' => 'nullable|array|max:100', 'lines.*.material_lines.*.routing_seq' => 'nullable|integer|min:1|max:100',
            'lines.*.material_lines.*.source_bom_line_idx' => 'nullable|integer',
            // 새로 더한 자재 줄을 품목 BOM 어디에 : 품목 BOM 줄 IDX( 그 줄의 대체 ) · NEW_LINE( 새 자재 줄 ) · 없으면 첫 줄의 대체
            'lines.*.material_lines.*.item_bom_target'     => ['nullable', 'regex:/^(NEW_LINE|\d+)$/']] + $rules;
    }

    // 줄 자재 : 자재 줄( 대체 자재 포함 ) · 품목 BOM 과 다른가 · 잠김( 작업지시 생성 )
    private function materialPayload(SalesOrderLine $l): array {
        $own = $this->boms->orderLineBom($l->sales_order_line_idx);
        return [
            'lines'    => $own ? $this->boms->linesPayload($own) : [],
            'modified' => $own ? $this->boms->differsFromBase($own) : false,
            'locked'   => $l->directedQty() > 0,
        ];
    }

    // 줄 공정( ③ ) : 공정 줄 · 품목 라우팅과 다른가 · 잠김( 작업지시 생성 )
    private function routingPayload(SalesOrderLine $l): array {
        $own = $this->routings->orderLineRouting($l->sales_order_line_idx);
        return [
            'lines'    => $own ? $this->routings->linesPayload($own) : [],
            'modified' => $own ? $this->routings->differsFromBase($own) : false,
            'locked'   => $l->directedQty() > 0,
        ];
    }

    // 수정 모달용
    private function toForm(SalesOrder $o): array {
        $drawings = $this->drawingsOf($o->lines);
        return [
            'sales_order_idx' => $o->sales_order_idx,
            'order_no'        => $o->order_no,
            'order_date'      => $o->order_date?->toDateString(),
            'partner_idx'     => $o->partner_idx,
            'partner_name'    => $o->partner?->partner_name,
            'partner_code'    => $o->partner?->partner_code,
            'order_name'      => $o->order_name,
            'customer_po_no'  => $o->customer_po_no,
            'manager_name'    => $o->manager_name,
            'status'          => $o->status,
            'approval_status' => $o->approval_status,
            'approval'        => app(\MesCore\Approval\Services\OrderApprovalGate::class)->progress(\MesCore\Order\Services\SalesOrderService::APPROVAL, $o),   // 결재 진행 ( 12-21 )
            'total_amount'    => (float) $o->total_amount,
            'remark'          => $o->remark,
            'locked'          => $o->hasDownstream(),
            'lines'           => $o->lines->map(fn (SalesOrderLine $l) => [
                'sales_order_line_idx' => $l->sales_order_line_idx,
                'item_idx'             => $l->item_idx,
                'item_code'            => $l->item?->item_code,
                'item_name'            => $l->item?->item_name,
                'item_spec'            => $l->item?->spec,
                'item_material'        => $l->item?->material,
                'item_type'            => $l->item?->item_type,
                'spec_unit'            => $l->item?->spec_unit,
                'qty'                  => (float) $l->qty,
                'unit_price'           => (float) $l->unit_price,
                'amount'               => (float) $l->amount,
                'due_date'             => $l->due_date?->toDateString(),
                ...$drawings[$l->sales_order_line_idx] ?? ['drawing_version_idx' => null, 'drawing_no' => null, 'drawing_files' => 0, 'drawing_latest_no' => null],   // 도면 버전 ( 12-01 )
                'produced_qty'         => (float) $l->produced_qty,
                'shipped_qty'          => (float) $l->shipped_qty,
                'repair_qty'           => (float) $l->repair_qty,   // 공정 중 현물 전환 ( 12-14 · 남은 출하에서 뺌 — 다시 만든 현물은 현물수정 수주로 )
                'line_status'          => $l->line_status,
                'locked'               => $l->hasDownstream(),
                'min_qty'              => $l->minQty(),
                'directed_qty'         => $l->directedQty(false),   // 작업지시에 담긴 수량 ( 수주 창의 [작업지시] )
                'work_orders'          => $l->directedWorkOrders(),   // 담은 작업지시 ( 있으면 그 지시를 연다 · 11-25 )
                'remark'               => $l->remark,
                'routing'              => $this->routingPayload($l),
                'material'             => $this->materialPayload($l),
            ])->values()->all(),
        ];
    }

    // 수주 화면의 도면 [+ 새 버전] ( 12-01 ) — 수주관리 쓰기 권한으로 새 버전만 ( 고치기 · 지우기는 도면 버전 관리에서 )
    public function drawingSave(Request $request) {
        if ($request->filled('drawing_version_idx')) abort(403, '도면 버전 수정은 도면 버전 관리에서 합니다.');
        return app(\MesCore\Document\Controllers\DrawingController::class)->save($request);
    }

    /**
     * 수주 품목 도면 ( 12-01 ) — { 줄 IDX: { drawing_version_idx, drawing_no, drawing_files, drawing_latest_no( 더 새 버전이 있으면 그 번호 ) } }
     */
    private function drawingsOf($lines): array {
        $lines = collect($lines);
        $dvIdxs = $lines->pluck('drawing_version_idx')->filter()->unique()->values()->all();
        $dv = DB::table('drawing_version')->whereIn('drawing_version_idx', $dvIdxs ?: [0])->pluck('version_no', 'drawing_version_idx');
        $files = DB::table('attachment')->where('ref_type', \MesCore\Document\Models\DrawingVersion::REF_TYPE)->whereIn('ref_idx', $dvIdxs ?: [0])
            ->groupBy('ref_idx')->selectRaw('ref_idx, COUNT(*) AS n')->pluck('n', 'ref_idx');
        $latest = DB::table('drawing_version as d')->whereIn('d.item_idx', $lines->pluck('item_idx')->unique()->all() ?: [0])
            ->whereRaw('d.drawing_version_idx = ( SELECT MAX(x.drawing_version_idx) FROM drawing_version x WHERE x.item_idx = d.item_idx )')
            ->get(['d.item_idx', 'd.drawing_version_idx', 'd.version_no'])->keyBy('item_idx');
        $out = [];
        foreach ($lines as $l) {
            $lt = $latest[$l->item_idx] ?? null;
            $out[$l->sales_order_line_idx] = [
                'drawing_version_idx' => $l->drawing_version_idx ? (int) $l->drawing_version_idx : null,
                'drawing_no'          => $l->drawing_version_idx ? ($dv[$l->drawing_version_idx] ?? null) : null,
                'drawing_files'       => (int) ($files[$l->drawing_version_idx] ?? 0),
                'drawing_latest_no'   => $lt && (int) $lt->drawing_version_idx !== (int) $l->drawing_version_idx ? $lt->version_no : null,
            ];
        }
        return $out;
    }
}
