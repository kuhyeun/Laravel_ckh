<?php

namespace MesCore\Purchase\Controllers;

use MesCore\Http\Controller;
use MesCore\Http\Concerns\SearchesKeyword;
use MesCore\Http\Concerns\RespondsWithList;
use MesCore\Config\Models\Item;
use MesCore\Config\Models\Partner;
use MesCore\Config\Models\ItemPartner;
use MesCore\Purchase\Models\PurchaseOrder;
use MesCore\Purchase\Models\PurchaseOrderLine;
use MesCore\Purchase\Services\PurchaseOrderService;
use MesCore\Purchase\Services\PurchaseRequestService;
use MesCore\Purchase\Models\PurchaseRequest;
use MesCore\Purchase\Services\PurchaseOrderSheetService;
use MesCore\Config\Services\SiteConfigService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

// 발주서관리 ( PUR-01 목록 · PUR-02 등록 / 수정 ) — docs/screens/40-구매자재.md
//   수주관리( SalesOrderController )와 같은 모양. 목록 한 행 = 발주 한 건 + 줄( _children )
class PurchaseOrderController extends Controller {
    use SearchesKeyword;
    use RespondsWithList;

    private const ATTRIBUTES = [
        'order_date'         => '발주일',
        'partner_idx'        => '구매처',
        'order_name'         => '발주명',
        'status'             => '상태',
        'remark'             => '비고',
        'lines'              => '품목',
        'lines.*.item_idx'   => '품목',
        'lines.*.qty'        => '수량',
        'lines.*.unit_price' => '단가',
        'lines.*.due_date'   => '입고 예정일',
        'lines.*.remark'     => '비고',
    ];

    private const SORTABLE = ['order_no', 'order_date', 'partner_name', 'next_due_date', 'total_amount'];

    // 품목 · 규격 · 재질 열 정렬 = 목록에 보이는 대표 품목( 첫 줄 )의 값 ( 11-25 )
    private function sortable(): array {
        $first = fn (string $col) => DB::table('purchase_order_line as fl')
            ->join('item as fi', 'fi.item_idx', '=', 'fl.item_idx')
            ->whereColumn('fl.purchase_order_idx', 'purchase_order.purchase_order_idx')
            ->orderBy('fl.line_no')
            ->limit(1)
            ->select("fi.{$col}");

        return self::SORTABLE + [
            'item_summary'  => $first('item_code'),
            'item_spec'     => $first('spec'),
            'item_material' => $first('material'),
        ];
    }

    public function __construct(private PurchaseOrderService $orders, private \MesCore\Purchase\Services\OrderMaterialDemand $demand) {}

    // [+ 수주 자재에서] : 확정 수주의 진행 중 줄 · 수주 자재( 주 자재 ) 소요 · 발주됨 · 남은 · 현재고
    public function orderMaterials(Request $request) {
        $v = $request->validate([
            'keyword'            => 'nullable|string|max:100',
            'search_field'       => ['nullable', \Illuminate\Validation\Rule::in(\MesCore\Purchase\Services\OrderMaterialDemand::KEYWORD_FIELDS)],   // 조건 + 검색어 ( 12-02 )
            'purchase_order_idx' => 'nullable|integer',   // 고치는 발주 — 발주됨에서 뺀다 ( 화면이 센다 )
            'include_done'       => 'nullable|boolean',
        ]);
        return response()->json(['rows' => $this->demand->rows($v['keyword'] ?? null, $v['purchase_order_idx'] ?? null, !empty($v['include_done']), null, $v['search_field'] ?? null)]);
    }

    // [계산] 탭 ( 11-20 ) : 기간 안에 발주해야 할 수주 · 생산계획 · 작업지시( 12-14 )의 자재 → 필요 · 재고 · 입고 대기 · 안전재고 · 발주 수량 ( PurchaseCalcService )
    public function calc(Request $request) {
        $v = $request->validate([
            'days'               => 'required|integer|min:0|max:365',
            'basis'              => 'required|in:ORDER,PLAN,WO',   // WO : 작업지시 ( 12-14 )
            'lead'               => 'required|integer|min:0|max:365',
            'subtract_produced'  => 'nullable|boolean',
            'include_overdue'    => 'nullable|boolean',   // 납기 · 시작일이 지난 줄도 ( 11-23 )
            'purchase_order_idx' => 'nullable|integer',   // 고치는 발주 — 입고 대기에서 뺀다 ( 화면이 이미 담은 줄 )
        ]);
        return response()->json((new \MesCore\Purchase\Services\PurchaseCalcService)->calc(
            (int) $v['days'], $v['basis'], (int) $v['lead'], !empty($v['subtract_produced']), $v['purchase_order_idx'] ?? null, !empty($v['include_overdue']),
        ));
    }

    // 목록 : 기간( 발주일 / 입고 예정일 ) + 검색어( 발주번호 · 발주명 · 품번 · 품명 ) + 구매처 + 상태
    public function list(Request $request) {
        $v = $request->validate([
            'date_basis'  => 'nullable|in:order_date,due_date',
            'from'        => 'nullable|date_format:Y-m-d',
            'to'          => 'nullable|date_format:Y-m-d|after_or_equal:from',
            'keyword'     => 'nullable|string|max:100',
            'partner_idx' => 'nullable|integer',
            'status'      => ['nullable', Rule::in(array_merge(['OPEN'], array_keys(PurchaseOrder::STATUSES)))],
        ], [], ['from' => '시작일', 'to' => '종료일']);

        $query = PurchaseOrder::query()
            ->select('purchase_order.*')
            ->addSelect([
                'partner_name'  => Partner::select('partner_name')->whereColumn('partner.partner_idx', 'purchase_order.partner_idx'),
                // 입고가 끝나지 않은 줄 중 가장 이른 입고 예정일 — 모두 끝났으면( 완료 · 마감 ) 전체 줄 중 가장 이른 날 ( 12-02 · 전에는 빈칸 )
                'next_due_date' => PurchaseOrderLine::selectRaw("COALESCE(MIN(CASE WHEN line_status = 'OPEN' THEN due_date END), MIN(CASE WHEN line_status != 'CANCELED' THEN due_date END), MIN(due_date))")
                    ->whereColumn('purchase_order_line.purchase_order_idx', 'purchase_order.purchase_order_idx'),
            ])
            ->with(['lines.item:item_idx,item_code,item_name,spec,material,spec_unit'])
            ->orderByDesc('order_date')
            ->orderByDesc('order_no');

        $this->applyFilters($query, $v);

        return $this->listResponse($request, $query, $this->sortable(), 'orders', fn (PurchaseOrder $o) => $this->toRow($o));
    }

    public function show(int $orderIdx) {
        $order = PurchaseOrder::with(['partner', 'lines.item', 'lines.sources.salesOrderLine.order', 'lines.sources.salesOrderLine.item'])->find($orderIdx);
        if (!$order) {
            return response()->json(['message' => 'NotFound'], 404);
        }
        return response()->json(['order' => $this->toForm($order)]);
    }

    // 발주서 인쇄 데이터 : 체크한 발주마다 한 부 + 발주처 직인 · 로고( data URI — 사이트설정 ) — 화면 PurchaseOrderPreview
    public function sheets(Request $request, PurchaseOrderSheetService $sheets, SiteConfigService $site) {
        $v = $request->validate(['ids' => 'required|array|min:1|max:200', 'ids.*' => 'integer']);
        $docs = PurchaseOrder::with(['partner', 'lines.item'])->whereIn('purchase_order_idx', $v['ids'])
            ->orderBy('order_date')->orderBy('purchase_order_idx')->get()
            ->map(fn (PurchaseOrder $o) => $sheets->build($o))->values();
        return response()->json([
            'docs'     => $docs,
            'images'   => ['seal' => $site->imageDataUri('seal'), 'logo' => $site->imageDataUri('logo')],
            // 기준정보관리 > 문서 양식의 발주서 기본 양식 ( 없으면 null — 화면이 예전 고정 배치로 그린다 · 11-18 )
            'template' => \MesCore\Config\Models\DocTemplate::forPrint('PURCHASE_ORDER'),
            'templates' => \MesCore\Config\Models\DocTemplate::choices('PURCHASE_ORDER'),   // 미리보기에서 양식 고르기 ( 11-26 )
        ]);
    }

    // 구매처 단가 ( 11-25 ) — 품목 「거래처」 탭에 이 구매처의 단가가 있는 품목만 { item_idx: 단가 } ( 없는 품목은 빠진다 → 화면이 그대로 둔다 )
    public function partnerPrices(Request $request) {
        $v = $request->validate([
            'partner_idx' => 'required|integer',
            'item_idxs'   => 'required|array|max:500',
            'item_idxs.*' => 'integer',
        ]);
        $prices = ItemPartner::where('partner_idx', $v['partner_idx'])
            ->whereIn('item_idx', $v['item_idxs'])
            ->whereNotNull('unit_price')
            ->pluck('unit_price', 'item_idx');

        return response()->json(['prices' => (object) $prices->map(fn ($p) => (float) $p)->all()]);
    }

    // 등록 · 수정 모달용 : 구매처( 구매처 구분 · 사용 중 ) + 품목( 사용 중 — 자재 먼저 )
    public function formData() {
        $partners = Partner::where('is_supplier', 'Y')->where('is_use', 'Y')
            ->orderBy('partner_name')
            ->forPicker()->get();

        // 품목 선택지는 보내지 않는다 — 화면의 ItemPicker 가 공용 검색( common.items.search )에서 30개씩
        return response()->json([
            'partners' => $partners,
            'today'    => now()->toDateString(),
            'approval_required' => app(\MesCore\Approval\Services\ApprovalService::class)->required(PurchaseOrderService::APPROVAL),   // 12-21 · 확정은 결재로
        ]);
    }

    public function save(Request $request) {
        $idx   = $request->input('purchase_order_idx');
        $order = $idx ? PurchaseOrder::find($idx) : null;
        if ($idx && !$order) {
            return response()->json(['message' => 'NotFound'], 404);
        }
        if ($order && !in_array($order->status, PurchaseOrder::EDITABLE_STATUSES, true)) {
            throw ValidationException::withMessages(['status' => [
                PurchaseOrder::STATUSES[$order->status] . ' 상태의 발주는 고칠 수 없습니다. [다시 열기] 후 고치세요.',
            ]]);
        }

        $data = $request->validate([
            'order_date'                      => 'required|date_format:Y-m-d',
            'partner_idx'                     => 'required|integer',
            'order_name'                      => 'nullable|string|max:100',
            'status'                          => ['required', Rule::in(PurchaseOrder::EDITABLE_STATUSES)],
            'remark'                          => 'nullable|string|max:2000',
            'lines'                           => 'required|array|min:1|max:200',
            'lines.*.purchase_order_line_idx' => 'nullable|integer',
            'lines.*.item_idx'                => 'required|integer',
            'lines.*.qty'                     => 'required|numeric|gt:0|max:999999999999',
            'lines.*.unit_price'              => 'nullable|numeric|min:0|max:9999999999999',
            'lines.*.due_date'                => 'required|date_format:Y-m-d',
            'lines.*.remark'                  => 'nullable|string|max:200',
            'lines.*.sales_order_line_idx'    => 'nullable|integer',   // 출처 수주 줄 ( 수주 자재에서 · 하나 — 예전 방식 )
            // 출처 여러 개 ( 11-24 · [합쳐서 담기] — 자재 한 줄 = 수주 여러 줄 · qty = 그 수주의 몫 )
            'lines.*.sources'                          => 'nullable|array|max:200',
            'lines.*.sources.*.sales_order_line_idx'   => 'required|integer',
            'lines.*.sources.*.qty'                    => 'nullable|numeric|min:0|max:999999999999',
            // 출처 구매요청 ( 11-30 · 「공구 요청」 탭에서 담은 줄 ) — qty = 그 요청의 몫
            'lines.*.requests'                              => 'nullable|array|max:50',
            'lines.*.requests.*.purchase_request_line_idx'  => 'required|integer',
            'lines.*.requests.*.qty'                        => 'nullable|numeric|min:0|max:999999999999',
        ], [
            'lines.required' => '품목을 하나 이상 넣으세요.',
            'lines.min'      => '품목을 하나 이상 넣으세요.',
            'lines.*.qty.gt' => '수량은 0보다 커야 합니다.',
        ], self::ATTRIBUTES);

        try {
            [$saved, $warnings] = $this->orders->save($data, $order);
        } catch (ValidationException $e) {
            throw $e;
        } catch (\Throwable $e) {
            Log::error('발주 저장 실패 : ' . $e->getMessage());
            return response()->json(['message' => 'Failed'], 500);
        }

        return response()->json([
            'message'  => 'Success',
            'warnings' => $warnings,
            'order'    => $this->toForm($saved),
        ]);
    }

    // 선택 삭제 : 입고가 없으면 지우고, 있으면 취소
    public function delete(Request $request) {
        $v = $request->validate([
            'purchase_order_idxs'   => 'required|array|min:1|max:500',
            'purchase_order_idxs.*' => 'integer',
        ]);

        $orders = PurchaseOrder::with('lines')->whereIn('purchase_order_idx', $v['purchase_order_idxs'])->get();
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
            Log::error('발주 삭제 실패 : ' . $e->getMessage());
            return response()->json(['message' => 'Failed'], 500);
        }

        return response()->json(['message' => 'Success'] + $result);
    }

    // ---- 전자결재 ( 12-21 · A안 — 승인 = 확정 · OrderApprovalGate ) — 승인 · 반려는 결재함( approval.box.* ) ----

    public function requestApproval(Request $request, \MesCore\Approval\Services\OrderApprovalGate $gate) {
        $v = $request->validate(['purchase_order_idx' => 'required|integer', 'comment' => 'nullable|string|max:500'], [], ['comment' => '상신 의견']);
        $order = PurchaseOrder::findOrFail($v['purchase_order_idx']);
        $gate->request(PurchaseOrderService::APPROVAL, $order, $v['comment'] ?? null);
        return response()->json(['message' => 'Success', 'order' => $this->toForm($order->fresh(['partner', 'lines.item']))]);
    }

    public function recallApproval(Request $request, \MesCore\Approval\Services\OrderApprovalGate $gate) {
        $order = PurchaseOrder::findOrFail($request->validate(['purchase_order_idx' => 'required|integer'])['purchase_order_idx']);
        $gate->recall($order);
        return response()->json(['message' => 'Success', 'order' => $this->toForm($order->fresh(['partner', 'lines.item']))]);
    }

    // 상태 바꾸기 : 마감( CLOSED ) · 다시 열기( CONFIRMED )
    public function status(Request $request) {
        $v = $request->validate([
            'purchase_order_idxs'   => 'required|array|min:1|max:500',
            'purchase_order_idxs.*' => 'integer',
            'status'                => 'required|in:CLOSED,CONFIRMED',
        ]);

        $orders = PurchaseOrder::whereIn('purchase_order_idx', $v['purchase_order_idxs'])->get();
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

    // 날짜만 고치기 ( 완료 발주의 [수정] · 11-25 ) — 발주일 order_date · 줄 입고 예정일 due_{줄 IDX}. 상태 · 번호 · 수량은 그대로
    public function editDate(Request $request) {
        $v     = $request->validate(['purchase_order_idx' => 'required|integer']);
        $order = PurchaseOrder::find($v['purchase_order_idx']);
        if (!$order) {
            return response()->json(['message' => 'NotFound'], 404);
        }

        $warnings = $this->orders->editDates($order, $request->except('purchase_order_idx'));

        return response()->json([
            'message'  => '날짜를 고쳤습니다.',
            'warnings' => $warnings,
            'order'    => $this->toForm($order->fresh(['partner', 'lines.item', 'lines.sources.salesOrderLine.order', 'lines.sources.salesOrderLine.item'])),
        ]);
    }

    // ---- 목록 ----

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
            'order_no'   => fn ($q, $kw) => $q->where('order_no', 'like', $kw),
            'order_name' => fn ($q, $kw) => $q->where('order_name', 'like', $kw),
            'item_code'  => fn ($q, $kw) => $q->whereHas('lines.item', fn ($r) => $r->where('item_code', 'like', $kw)),
            'item_name'  => fn ($q, $kw) => $q->whereHas('lines.item', fn ($r) => $r->where('item_name', 'like', $kw)),
        ]);

        if (!empty($v['partner_idx'])) {
            $query->where('partner_idx', $v['partner_idx']);
        }

        $status = $v['status'] ?? null;
        if ($status === 'OPEN') {
            $query->whereIn('status', ['DRAFT', 'CONFIRMED']);
        } elseif ($status) {
            $query->where('status', $status);
        }
    }

    private function toRow(PurchaseOrder $o): array {
        $lines = $o->lines;
        $first = $lines->first();
        $units = $lines->map(fn ($l) => $l->item?->spec_unit)->unique();

        return [
            'purchase_order_idx' => $o->purchase_order_idx,
            'order_no'           => $o->order_no,
            'order_date'         => $o->order_date?->toDateString(),
            'partner_idx'        => $o->partner_idx,
            'partner_name'       => $o->partner_name,
            'order_name'         => $o->order_name,
            'item_summary'       => $first ? \MesCore\Config\Models\Item::labelOf($first->item, $lines->count() > 1) . ($lines->count() > 1 ? ' 외 ' . ($lines->count() - 1) . '건' : '') : '',
            'total_qty'          => $units->count() === 1 ? (float) $lines->sum('qty') : null,
            'total_amount'       => (float) $o->total_amount,
            'next_due_date'      => $o->next_due_date,
            'status'             => $o->status,
            'approval_status'    => $o->approval_status,   // 12-21 · 목록 상태 옆 결재 표시
            'line_count'         => $lines->count(),
            'done_count'         => $lines->where('line_status', 'DONE')->count(),
            '_children'          => $lines->map(fn (PurchaseOrderLine $l) => [
                'purchase_order_idx'      => $o->purchase_order_idx,
                'purchase_order_line_idx' => $l->purchase_order_line_idx,
                'is_line'                 => true,
                'order_no'                => $o->order_no,   // 엑셀 펼침용
                'order_date'              => $o->order_date?->toDateString(),
                'partner_name'            => $o->partner_name,
                'order_name'              => $o->order_name,
                'line_no'                 => $l->line_no,
                'item_code'               => $l->item?->item_code,
                'item_name'               => $l->item?->item_name,
                'item_spec'               => $l->item?->spec,
                'item_material'           => $l->item?->material,
                'spec_unit'               => $l->item?->spec_unit,
                'qty'                     => (float) $l->qty,
                'unit_price'              => (float) $l->unit_price,
                'amount'                  => (float) $l->amount,
                'due_date'                => $l->due_date?->toDateString(),
                'received_qty'            => (float) $l->received_qty,
                'failed_qty'              => $this->failedOf($l),   // 수입검사 불합격 ( 다시 안 받음 — 받음 + 불합격 = 완료 )
                'other_qty'               => app(\MesCore\Purchase\Services\ReceiptService::class)->otherItemQty($l),   // 다른 품목으로 받은 합격분 ( 12-02 · 받음 + 불합격 + 다른 품목 = 완료 )
                'line_status'             => $l->line_status,
                'status'                  => $o->status,
            ])->values()->all(),
        ];
    }

    // 발주 줄의 수입검사 불합격 합 ( 11-11 — 불합격분은 다시 받지 않아 받음 + 불합격이면 줄 완료 )
    private function failedOf(PurchaseOrderLine $l): float {
        return app(\MesCore\Purchase\Services\ReceiptService::class)->failedQty((int) $l->purchase_order_line_idx);
    }

    private function toForm(PurchaseOrder $o): array {
        return [
            'purchase_order_idx' => $o->purchase_order_idx,
            'order_no'           => $o->order_no,
            'order_date'         => $o->order_date?->toDateString(),
            'partner_idx'        => $o->partner_idx,
            'partner_name'       => $o->partner?->partner_name,
            'partner_code'       => $o->partner?->partner_code,
            'order_name'         => $o->order_name,
            'status'             => $o->status,
            'approval_status'    => $o->approval_status,
            'approval'           => app(\MesCore\Approval\Services\OrderApprovalGate::class)->progress(PurchaseOrderService::APPROVAL, $o),   // 결재 진행 ( 12-21 )
            'total_amount'       => (float) $o->total_amount,
            'remark'             => $o->remark,
            'locked'             => $o->hasDownstream(),
            'lines'              => $o->lines->map(fn (PurchaseOrderLine $l) => [
                'purchase_order_line_idx' => $l->purchase_order_line_idx,
                'item_idx'                => $l->item_idx,
                'item_code'               => $l->item?->item_code,
                'item_name'               => $l->item?->item_name,
                'item_spec'               => $l->item?->spec,
                'item_material'           => $l->item?->material,
                'spec_unit'               => $l->item?->spec_unit,
                'qty'                     => (float) $l->qty,
                'unit_price'              => (float) $l->unit_price,
                'amount'                  => (float) $l->amount,
                'due_date'                => $l->due_date?->toDateString(),
                'received_qty'            => (float) $l->received_qty,
                'failed_qty'              => $this->failedOf($l),   // 수입검사 불합격 ( 다시 안 받음 — 받음 + 불합격 = 완료 )
                'other_qty'               => app(\MesCore\Purchase\Services\ReceiptService::class)->otherItemQty($l),   // 다른 품목으로 받은 합격분 ( 12-02 · 받음 + 불합격 + 다른 품목 = 완료 )
                'line_status'             => $l->line_status,
                'locked'                  => $l->hasDownstream(),
                'min_qty'                 => $l->minQty(),
                'remark'                  => $l->remark,
            ] + $this->sourceOf($l) + $this->requestOf($l))->values()->all(),
        ];
    }

    // 줄 출처 구매요청 ( 11-30 ) — [ { purchase_request_line_idx, purchase_request_idx, qty, label "PR-…" } ]
    private function requestOf(PurchaseOrderLine $l): array {
        return ['requests' => DB::table('purchase_order_line_request as r')
            ->join('purchase_request_line as q', 'q.purchase_request_line_idx', '=', 'r.purchase_request_line_idx')
            ->join('purchase_request as p', 'p.purchase_request_idx', '=', 'q.purchase_request_idx')
            ->where('r.purchase_order_line_idx', $l->purchase_order_line_idx)->orderBy('r.purchase_order_line_request_idx')
            ->get(['r.purchase_request_line_idx', 'q.purchase_request_idx', 'r.qty', 'p.request_no', 'p.need_date'])
            ->map(fn ($x) => ['purchase_request_line_idx' => (int) $x->purchase_request_line_idx, 'purchase_request_idx' => (int) $x->purchase_request_idx,
                'qty' => (float) $x->qty, 'label' => "구매요청 {$x->request_no}" . ($x->need_date ? " · 필요일 {$x->need_date}" : '')])->all()];
    }

    // ---- 공구 요청 탭 ( 11-30 ) — 공구 관리에서 올린 구매요청 · 골라서 발주 · 반려 · 완료 처리 ----

    public function requests(Request $request, PurchaseRequestService $svc) {
        $v = $request->validate([
            'from'    => 'nullable|date', 'to' => 'nullable|date',
            'status'  => ['nullable', Rule::in(array_merge(['OPEN'], array_keys(PurchaseRequest::STATUSES)))],
            'keyword' => 'nullable|string|max:100',
        ]);
        $q = $svc->query('TOOL')
            ->when($v['from'] ?? null, fn ($q, $d) => $q->where('request_date', '>=', $d))
            ->when($v['to'] ?? null, fn ($q, $d) => $q->where('request_date', '<=', $d))
            ->when(($v['status'] ?? null) === 'OPEN', fn ($q) => $q->whereIn('status', PurchaseRequest::OPEN_STATUSES))
            ->when(!in_array($v['status'] ?? 'OPEN', ['OPEN', ''], true), fn ($q) => $q->where('status', $v['status']))
            ->tap(fn ($q) => $this->applyKeyword($q, $v['keyword'] ?? null, [
                'request_no' => fn ($q, $kw) => $q->where('request_no', 'like', $kw),
                'item'       => fn ($q, $kw) => $q->whereHas('lines.item', fn ($i) => $i->where('item_code', 'like', $kw)->orWhere('item_name', 'like', $kw)),
                'reason'     => fn ($q, $kw) => $q->where('reason', 'like', $kw),
            ]));
        $ctx = [];
        return $this->listResponse($request, $q, ['request_no', 'request_date', 'need_date', 'status'], 'rows',
            function (PurchaseRequest $r) use (&$ctx, $svc) { return $svc->toRow($r, $ctx); }, function ($rows) use (&$ctx, $svc) { $ctx = $svc->prepare($rows); });
    }

    // 발주 대기 건수 ( 탭 숫자 )
    public function requestCount() {
        return response()->json(['count' => PurchaseRequest::where('request_type', 'TOOL')->whereIn('status', PurchaseRequest::OPEN_STATUSES)->count()]);
    }

    // 발주 창에 담을 요청 품목 ( 남은 수량 ) + 품목별 등록 구매처
    public function requestLines(Request $request, PurchaseRequestService $svc) {
        $v = $request->validate(['purchase_request_idxs' => 'required|array|min:1|max:100', 'purchase_request_idxs.*' => 'integer']);
        $lines = $svc->linesForOrder($v['purchase_request_idxs']);
        return response()->json(['lines' => $lines, 'suppliers' => $this->suppliersOf(array_column($lines, 'item_idx'))]);
    }

    public function requestReject(Request $request, PurchaseRequestService $svc) {
        $v = $request->validate([
            'purchase_request_idxs' => 'required|array|min:1|max:100', 'purchase_request_idxs.*' => 'integer',
            'reason' => 'required|string|max:200',
        ], [], ['reason' => '반려 사유']);
        return response()->json(['message' => 'Success', 'done' => $svc->reject($v['purchase_request_idxs'], $v['reason'])]);
    }

    public function requestClose(Request $request, PurchaseRequestService $svc) {
        $v = $request->validate(['purchase_request_idxs' => 'required|array|min:1|max:100', 'purchase_request_idxs.*' => 'integer']);
        return response()->json(['message' => 'Success', 'done' => $svc->close($v['purchase_request_idxs'])]);
    }

    // 품목별 등록 구매처 ( 품목 「거래처」 · 공구의 주 구매처 ) — 발주 창의 「구매처가 다릅니다」
    public function itemSuppliers(Request $request) {
        $v = $request->validate(['item_idxs' => 'required|array|max:500', 'item_idxs.*' => 'integer']);
        return response()->json(['suppliers' => $this->suppliersOf($v['item_idxs'])]);
    }

    /** { item_idx: [ { partner_idx, partner_name, is_main } ] } — 주 거래처 먼저 */
    private function suppliersOf(array $itemIdxs): object {
        return (object) DB::table('item_partner as ip')->join('partner as p', 'p.partner_idx', '=', 'ip.partner_idx')
            ->whereIn('ip.item_idx', $itemIdxs ?: [0])
            ->orderByRaw("ip.is_main = 'Y' DESC")->orderBy('ip.sort_order')
            ->get(['ip.item_idx', 'ip.partner_idx', 'p.partner_name', 'ip.is_main'])
            ->groupBy('item_idx')->map(fn ($g) => $g->map(fn ($x) => ['partner_idx' => (int) $x->partner_idx, 'partner_name' => $x->partner_name, 'is_main' => $x->is_main === 'Y'])->values()->all())
            ->all();
    }

    // 줄 출처 ( 수주 자재에서 내린 줄 ) : 여러 개( 11-24 · 합쳐서 담은 줄 ) — [ { sales_order_line_idx, qty( 그 수주의 몫 ), label "SO-… #n · 제품" } ]
    private function sourceOf(PurchaseOrderLine $l): array {
        $srcs = ($l->relationLoaded('sources') ? $l->sources : $l->sources()->with('salesOrderLine.order', 'salesOrderLine.item')->get())
            ->sortBy('purchase_order_line_source_idx')->values();
        return [
            'sources' => $srcs->map(fn ($s) => [
                'sales_order_line_idx' => (int) $s->sales_order_line_idx,
                'sales_order_idx'      => $s->salesOrderLine?->sales_order_idx ? (int) $s->salesOrderLine->sales_order_idx : null,   // 눌러서 그 수주 열기 ( 11-25 )
                'qty'                  => (float) $s->qty,
                'label'                => $s->salesOrderLine ? "{$s->salesOrderLine->order?->order_no} #{$s->salesOrderLine->line_no} · " . \MesCore\Support\ItemLabel::of($s->salesOrderLine->item) : "#{$s->sales_order_line_idx}",
            ])->all(),
        ];
    }
}
