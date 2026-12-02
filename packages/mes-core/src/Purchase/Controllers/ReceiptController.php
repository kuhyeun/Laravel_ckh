<?php

namespace MesCore\Purchase\Controllers;

use MesCore\Http\Controller;
use MesCore\Http\Concerns\SearchesKeyword;
use MesCore\Http\Concerns\RespondsWithList;
use MesCore\Config\Models\Item;
use MesCore\Config\Models\Partner;
use MesCore\Config\Models\Warehouse;
use MesCore\Purchase\Models\PurchaseOrderLine;
use MesCore\Purchase\Services\ReceiptService;
use MesCore\Stock\Models\StockTxn;
use MesCore\Stock\Models\StockTxnLine;
use MesCore\Stock\Services\LotService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

// 입고관리 ( PUR-03 ) — docs/screens/40-구매자재.md §11
//   목록 한 행 = 입고 한 건 + 줄( _children ). 기본 정렬은 등록 시각 최근 먼저 ( 재고-수불-설계 §4.3 )
//   수정은 없다 — 줄 취소( 역분개 ) 후 다시 입고. 검사완료는 입고검사 API( 같은 창 )
class ReceiptController extends Controller {
    use SearchesKeyword;
    use RespondsWithList;

    private const ATTRIBUTES = [
        'partner_idx'                     => '구매처',
        'occurred_at'                     => '입고일시',
        'lot_rule_idx'                    => 'LOT 규칙',
        'remark'                          => '비고',
        'lines'                           => '품목',
        'lines.*.item_idx'                => '품목',
        'lines.*.qty'                     => '입고 수량',
        'lines.*.warehouse_idx'           => '창고',
        'lines.*.spec_value'              => '규격',
        'lines.*.external_lot_no'         => '공급처 LOT',
        'lines.*.heat_no'                 => 'Heat No',
        'lines.*.purchase_order_line_idx' => '발주',
    ];

    private const SORTABLE = ['txn_no', 'occurred_at', 'recorded_at', 'partner_name'];

    // 품목 · 규격 · 재질 열 정렬 = 목록에 보이는 대표 품목( 첫 줄 )의 값 ( 11-25 )
    private function sortable(): array {
        $first = fn (string $col) => DB::table('stock_txn_line as fl')
            ->join('item as fi', 'fi.item_idx', '=', 'fl.item_idx')
            ->whereColumn('fl.stock_txn_idx', 'stock_txn.stock_txn_idx')
            ->orderBy('fl.line_no')
            ->limit(1)
            ->select("fi.{$col}");

        return self::SORTABLE + [
            'item_summary'  => $first('item_code'),
            'item_spec'     => $first('spec'),
            'item_material' => $first('material'),
        ];
    }

    public function __construct(private ReceiptService $receipts, private LotService $lots) {}

    // 목록 : 입고일 기간 + 검색어( 입고번호 · 발주번호 · 품번 · 품명 · LOT · 공급처 LOT ) + 구매처 + 상태
    public function list(Request $request) {
        $v = $request->validate([
            'from'        => 'nullable|date_format:Y-m-d',
            'to'          => 'nullable|date_format:Y-m-d|after_or_equal:from',
            'keyword'     => 'nullable|string|max:100',
            'partner_idx' => 'nullable|integer',
            'status'      => ['nullable', Rule::in(array_keys(StockTxn::STATUSES))],
        ], [], ['from' => '시작일', 'to' => '종료일']);

        $query = StockTxn::query()
            ->select('stock_txn.*')
            ->addSelect(['partner_name' => Partner::select('partner_name')->whereColumn('partner.partner_idx', 'stock_txn.partner_idx')])
            ->where('txn_type', ReceiptService::TXN_TYPE)
            ->with(['lines.item:item_idx,item_code,item_name,spec,material,item_kind,spec_unit', 'lines.lot', 'lines.warehouse:warehouse_idx,warehouse_name',
                    'lines.purchaseOrderLine.order:purchase_order_idx,order_no', 'lines.purchaseOrderLine.item:item_idx,item_code,item_name'])   // 발주 품목 ( 다른 품목 입고 표시 · 12-02 )
            ->orderByDesc('recorded_at')
            ->orderByDesc('stock_txn_idx');

        if (!empty($v['from'])) $query->where('occurred_at', '>=', $v['from'] . ' 00:00:00');
        if (!empty($v['to']))   $query->where('occurred_at', '<=', $v['to'] . ' 23:59:59');
        if (!empty($v['partner_idx'])) $query->where('partner_idx', $v['partner_idx']);
        if (!empty($v['status']))      $query->where('status', $v['status']);
        $this->applyKeyword($query, $v['keyword'] ?? null, [
            'txn_no'          => fn ($q, $kw) => $q->where('txn_no', 'like', $kw),
            'item_code'       => fn ($q, $kw) => $q->whereHas('lines.item', fn ($r) => $r->where('item_code', 'like', $kw)),
            'item_name'       => fn ($q, $kw) => $q->whereHas('lines.item', fn ($r) => $r->where('item_name', 'like', $kw)),
            'lot_no'          => fn ($q, $kw) => $q->whereHas('lines.lot', fn ($r) => \MesCore\Stock\Models\Lot::whereNoLike($r, $kw, '')),
            'external_lot_no' => fn ($q, $kw) => $q->whereHas('lines.lot', fn ($r) => $r->where('external_lot_no', 'like', $kw)),
            'heat_no'         => fn ($q, $kw) => $q->whereHas('lines.lot', fn ($r) => $r->where('heat_no', 'like', $kw)),
            'po_no'           => fn ($q, $kw) => $q->whereHas('lines.purchaseOrderLine.order', fn ($r) => $r->where('order_no', 'like', $kw)),
        ]);

        return $this->listResponse($request, $query, $this->sortable(), 'receipts', fn (StockTxn $t) => $this->toRow($t));
    }

    public function show(int $txnIdx) {
        $txn = StockTxn::with(['partner', 'lines.item', 'lines.lot', 'lines.warehouse', 'lines.purchaseOrderLine.order'])
            ->where('txn_type', ReceiptService::TXN_TYPE)->find($txnIdx);
        if (!$txn) {
            return response()->json(['message' => 'NotFound'], 404);
        }
        $row = $this->toRow($txn);
        $row['remark'] = $txn->remark;
        return response()->json(['receipt' => $row]);
    }

    // 등록 모달 : 구매처 · 품목 · 창고 · LOT 설정
    public function formData() {
        $partners = Partner::where('is_supplier', 'Y')->where('is_use', 'Y')
            ->orderBy('partner_name')->forPicker()->get();

        // 품목 선택지는 보내지 않는다 — 화면의 ItemPicker 가 공용 검색( common.items.search )에서 30개씩
        $rules = $this->lots->materialRules()->map(fn ($r) => [
            'lot_rule_idx'  => $r->lot_rule_idx,
            'lot_rule_name' => $r->lot_rule_name,
            'partner_mode'  => $this->lots->partnerMode($r),
        ])->values();

        return response()->json([
            'partners'   => $partners,
            'warehouses' => Warehouse::options(),
            'lot'        => [
                'enabled' => $this->lots->enabled(),
                'source'  => $this->lots->materialSource(),
                'rules'   => $rules,
            ],
            'now'        => now()->format('Y-m-d\TH:i'),
            // 다른 품목 입고 줄의 [+ 새 자재 등록] ( 12-02 · 품목관리 쓰기 권한 — 품목관리에 없는 자재가 들어왔을 때 )
            'can_create_item' => app(\MesCore\Menu\Services\MenuPermissionService::class)->canPageForMe('Config/ItemManage', 'can_write'),
        ]);
    }

    // 발주 불러오기 : 그 구매처의 확정 발주 중 입고가 덜 된 줄
    public function poLines(Request $request) {
        $v = $request->validate(['partner_idx' => 'required|integer']);

        $lines = PurchaseOrderLine::with(['order:purchase_order_idx,order_no,order_date,status,partner_idx', 'item:item_idx,item_code,item_name,spec,material,item_type,item_kind,spec_unit'])
            ->where('line_status', 'OPEN')
            ->whereHas('order', fn ($q) => $q->where('partner_idx', $v['partner_idx'])->where('status', 'CONFIRMED'))
            ->orderBy('due_date')->orderBy('purchase_order_line_idx')
            ->get();
        $waiting = $this->receipts->waitingByLine($lines->pluck('purchase_order_line_idx')->all());   // 한 번에 ( 전에는 줄마다 )
        $lines = $lines
            ->map(fn (PurchaseOrderLine $l) => [
                'purchase_order_line_idx' => $l->purchase_order_line_idx,
                'order_no'                => $l->order->order_no,
                'line_no'                 => $l->line_no,
                'order_date'              => $l->order->order_date?->toDateString(),
                'due_date'                => $l->due_date?->toDateString(),
                'item_idx'                => $l->item_idx,
                'item_code'               => $l->item?->item_code,
                'item_name'               => $l->item?->item_name,
                'item_spec'               => $l->item?->spec,
                'item_material'           => $l->item?->material,
                'item_kind'               => $l->item?->item_kind,
                'item_type'               => $l->item?->item_type,
                'spec_unit'               => $l->item?->spec_unit,
                'qty'                     => (float) $l->qty,
                'received_qty'            => (float) $l->received_qty,
                'remaining'               => $this->receipts->remainingQty($l, $waiting[$l->purchase_order_line_idx] ?? 0.0),
            ])
            ->filter(fn ($l) => $l['remaining'] > 0)
            ->values();

        return response()->json(['lines' => $lines]);
    }

    // 입고 대기 ( 12-01 · 입고관리 「입고 대기」 탭 ) — 확정 발주 중 덜 받은 품목 ( 구매처 상관없이 ) · 입고 예정일 순
    //   거르기 : 입고 예정일 기간 · 구매처 · 품목 대분류( 자재 · 제품 · 공구 ) · 검색어( 발주번호 · 품번 · 품명 ) · 지난 것만
    public function pending(Request $request) {
        $v = $request->validate([
            'from' => 'nullable|date_format:Y-m-d', 'to' => 'nullable|date_format:Y-m-d',
            'partner_idx' => 'nullable|integer', 'item_type' => 'nullable|in:MATERIAL,PRODUCT,TOOL',
            'keyword' => 'nullable|string|max:100', 'late_only' => 'nullable|in:0,1',
        ]);
        $lines = PurchaseOrderLine::query()
            ->with(['order:purchase_order_idx,order_no,order_date,status,partner_idx', 'order.partner:partner_idx,partner_name',
                    'item:item_idx,item_code,item_name,spec,material,item_type,item_kind,spec_unit'])
            ->where('line_status', 'OPEN')
            ->whereHas('order', fn ($q) => $q->where('status', 'CONFIRMED')->when($v['partner_idx'] ?? null, fn ($o, $p) => $o->where('partner_idx', $p)))
            ->when($v['from'] ?? null, fn ($q, $d) => $q->where('due_date', '>=', $d))
            ->when($v['to'] ?? null, fn ($q, $d) => $q->where('due_date', '<=', $d))
            ->when(($v['late_only'] ?? '0') === '1', fn ($q) => $q->where('due_date', '<', now()->toDateString()))
            ->when($v['item_type'] ?? null, fn ($q, $t) => $q->whereHas('item', fn ($i) => $i->where('item_type', $t)))
            ->tap(fn ($q) => $this->applyKeyword($q, $v['keyword'] ?? null, [
                'po_no'     => fn ($q, $kw) => $q->whereHas('order', fn ($o) => $o->where('order_no', 'like', $kw)),
                'item_code' => fn ($q, $kw) => $q->whereHas('item', fn ($i) => $i->where('item_code', 'like', $kw)),
                'item_name' => fn ($q, $kw) => $q->whereHas('item', fn ($i) => $i->where('item_name', 'like', $kw)),
            ]))
            ->orderBy('due_date')->orderBy('purchase_order_line_idx')
            ->limit(1000)->get();
        $waiting = $this->receipts->waitingByLine($lines->pluck('purchase_order_line_idx')->all());
        $rows = $lines->map(fn (PurchaseOrderLine $l) => [
            'purchase_order_line_idx' => $l->purchase_order_line_idx,
            'purchase_order_idx'      => $l->purchase_order_idx,
            'order_no'                => $l->order->order_no,
            'line_no'                 => $l->line_no,
            'order_date'              => $l->order->order_date?->toDateString(),
            'due_date'                => $l->due_date?->toDateString(),
            'partner_idx'             => (int) $l->order->partner_idx,
            'partner_name'            => $l->order->partner?->partner_name,
            'item_idx'                => $l->item_idx,
            'item_code'               => $l->item?->item_code,
            'item_name'               => $l->item?->item_name,
            'item_spec'               => $l->item?->spec,
            'item_material'           => $l->item?->material,
            'item_type'               => $l->item?->item_type,
            'spec_unit'               => $l->item?->spec_unit,
            'qty'                     => (float) $l->qty,
            'received_qty'            => (float) $l->received_qty,
            'waiting_qty'             => (float) ($waiting[$l->purchase_order_line_idx] ?? 0),   // 다른 입고에서 검사대기
            'remaining'               => $this->receipts->remainingQty($l, $waiting[$l->purchase_order_line_idx] ?? 0.0),
        ])->filter(fn ($r) => $r['remaining'] > 0)->values();

        return response()->json(['rows' => $rows, 'total' => $rows->count()]);
    }

    // 입고 대기 건수 ( 탭 숫자 — 덜 받은 확정 발주 품목 수 )
    // 탭 숫자 = 입고 대기 목록과 같은 기준 ( 12-02 · 남은 수량 > 0 — 검사대기 · 불합격 · 다른 품목으로 받은 것은 뺀다 )
    //   전에는 열린 발주 줄을 그냥 세어, 검사대기로 다 받은 줄도 숫자에 들어가 목록( 0건 )과 달랐다
    public function pendingCount() {
        $lines   = PurchaseOrderLine::where('line_status', 'OPEN')->whereHas('order', fn ($q) => $q->where('status', 'CONFIRMED'))->get();
        $waiting = $this->receipts->waitingByLine($lines->pluck('purchase_order_line_idx')->all());
        $count   = $lines->filter(fn (PurchaseOrderLine $l) => $this->receipts->remainingQty($l, $waiting[$l->purchase_order_line_idx] ?? 0.0) > 0)->count();
        return response()->json(['count' => $count]);
    }

    // 줄마다 입고검사 방식 미리 보기 ( 저장할 때 서버가 다시 정한다 )
    public function inspModes(Request $request) {
        $v = $request->validate([
            'partner_idx' => 'required|integer',
            'item_idxs'   => 'required|array|max:200',
            'item_idxs.*' => 'integer',
        ]);
        $modes = collect(array_unique($v['item_idxs']))
            ->mapWithKeys(fn ($i) => [$i => $this->receipts->inspectionMode((int) $i, (int) $v['partner_idx'])]);

        return response()->json(['modes' => $modes]);
    }

    public function save(Request $request) {
        $data = $request->validate([
            'partner_idx'                     => 'required|integer',
            'occurred_at'                     => 'required|date_format:Y-m-d\TH:i',
            'lot_rule_idx'                    => 'nullable|integer',
            'with_partner'                    => 'nullable|boolean',
            'remark'                          => 'nullable|string|max:2000',
            'lines'                           => 'required|array|min:1|max:200',
            'lines.*.item_idx'                => 'required|integer',
            'lines.*.qty'                     => 'required|numeric|gt:0|max:999999999999',
            'lines.*.warehouse_idx'           => 'required|integer',
            'lines.*.spec_value'              => 'nullable|numeric|gt:0|max:999999999999',
            'lines.*.external_lot_no'         => 'nullable|string|max:50',
            'lines.*.heat_no'                 => 'nullable|string|max:50',
            'lines.*.purchase_order_line_idx' => 'nullable|integer',
            'lines.*.remark'                  => 'nullable|string|max:200',
        ], [
            'lines.required'   => '품목을 하나 이상 넣으세요.',
            'lines.min'        => '품목을 하나 이상 넣으세요.',
            'lines.*.qty.gt'   => '입고 수량은 0보다 커야 합니다.',
        ], self::ATTRIBUTES);

        try {
            [$txn, $warnings] = $this->receipts->create($data);
        } catch (ValidationException $e) {
            throw $e;
        } catch (\Throwable $e) {
            Log::error('입고 저장 실패 : ' . $e->getMessage());
            return response()->json(['message' => 'Failed'], 500);
        }

        return response()->json([
            'message'  => 'Success',
            'warnings' => $warnings,
            'receipt'  => ['stock_txn_idx' => $txn->stock_txn_idx, 'txn_no' => $txn->txn_no, 'status' => $txn->status],
        ]);
    }

    // 줄 취소 ( 여러 줄 ) — 검사대기는 그냥, 입고완료는 역분개. 하나라도 막히면 전부 되돌린다
    public function cancel(Request $request) {
        $v = $request->validate([
            'line_idxs'   => 'required|array|min:1|max:200',
            'line_idxs.*' => 'integer',
        ]);

        $lines = StockTxnLine::with('txn')->whereIn('stock_txn_line_idx', $v['line_idxs'])
            ->whereHas('txn', fn ($q) => $q->where('txn_type', ReceiptService::TXN_TYPE))
            ->get();
        if ($lines->isEmpty()) {
            return response()->json(['message' => 'NotFound'], 404);
        }

        // 폐기한 라벨 장수 — 화면이 "붙어 있는 라벨을 떼세요" 를 알린다
        $scrapped = DB::transaction(fn () => $lines->sum(fn ($line) => $this->receipts->cancelLine($line)));

        return response()->json(['message' => 'Success', 'canceled' => $lines->count(), 'labels_scrapped' => $scrapped]);
    }

    // 입고일시 수정 ( 11-25 · 날짜만 — 수량 · LOT · 창고 · 비고는 그대로 ) — 이 입고가 만든 LOT 의 입고일도 같이
    public function editDate(Request $request) {
        $v  = $request->validate(['stock_txn_idx' => 'required|integer']);
        $at = \MesCore\Support\DateEdit::dateTime($request->input('occurred_at'), 'occurred_at', '입고일시');

        [$txn, $warnings] = $this->receipts->editDate((int) $v['stock_txn_idx'], $at);

        return response()->json([
            'message'  => '입고일시를 고쳤습니다.',
            'warnings' => $warnings,
            'receipt'  => ['stock_txn_idx' => $txn->stock_txn_idx, 'occurred_at' => $txn->occurred_at?->format('Y-m-d H:i')],
        ]);
    }

    // ---- 내부 ----

    private function toRow(StockTxn $t): array {
        $lines = $t->lines;
        $first = $lines->first();
        $poNos = $lines->map(fn ($l) => $l->purchaseOrderLine?->order?->order_no)->filter()->unique()->values();
        $wait  = $lines->where('line_status', 'WAIT')->count();
        $units = $lines->map(fn ($l) => $l->item?->spec_unit)->unique();
        $live  = $lines->where('line_status', '!=', 'CANCELED');

        return [
            'stock_txn_idx' => $t->stock_txn_idx,
            'txn_no'        => $t->txn_no,
            'occurred_at'   => $t->occurred_at?->format('Y-m-d H:i'),
            'recorded_at'   => $t->recorded_at?->format('Y-m-d H:i'),
            'partner_idx'   => $t->partner_idx,
            'partner_name'  => $t->partner_name ?? $t->partner?->partner_name,
            'po_summary'    => $poNos->isEmpty() ? '( 직접 )' : $poNos->first() . ($poNos->count() > 1 ? ' 외 ' . ($poNos->count() - 1) : ''),
            'item_summary'  => $first ? \MesCore\Config\Models\Item::labelOf($first->item, $lines->count() > 1) . ($lines->count() > 1 ? ' 외 ' . ($lines->count() - 1) . '건' : '') : '',
            'total_qty'     => $units->count() === 1 ? (float) $lines->where('line_status', '!=', 'CANCELED')->sum('qty') : null,
            // 발주 · 불량 · 입고( 재고에 잡힌 = 합격 ) 합 — 단위가 하나일 때만 ( 취소 줄 빼고 ) / 검사대기는 따로
            //   같은 발주 줄을 여러 줄( 다른 품목 입고 · 12-02 )로 받았으면 그 발주 수량은 한 번만
            'po_qty_total'  => $units->count() === 1 && $live->contains(fn ($l) => $l->purchaseOrderLine) ? (float) $live->filter(fn ($l) => $l->purchaseOrderLine)->unique('purchase_order_line_idx')->sum(fn ($l) => (float) $l->purchaseOrderLine->qty) : null,
            'fail_total'    => $units->count() === 1 ? (float) $live->sum('fail_qty') : null,
            'pass_total'    => $units->count() === 1 ? (float) $live->where('line_status', 'DONE')->sum('pass_qty') : null,
            'wait_total'    => $units->count() === 1 ? (float) $live->where('line_status', 'WAIT')->sum('qty') : null,
            'status'        => $t->status,
            'wait_count'    => $wait,
            'line_count'    => $lines->count(),
            '_children'     => $lines->map(fn (StockTxnLine $l) => [
                'stock_txn_idx'           => $t->stock_txn_idx,
                'stock_txn_line_idx'      => $l->stock_txn_line_idx,
                'is_line'                 => true,
                'txn_no'                  => $t->txn_no,
                'line_no'                 => $l->line_no,
                'item_idx'                => $l->item_idx,
                'item_code'               => $l->item?->item_code,
                'item_name'               => $l->item?->item_name,
                'item_spec'               => $l->item?->spec,
                'item_material'           => $l->item?->material,
                'spec_unit'               => $l->item?->spec_unit,
                'lot_idx'                 => $l->lot_idx,
                'lot_no'                  => $l->lot?->lot_no,
                'external_lot_no'         => $l->lot?->external_lot_no,
                'heat_no'                 => $l->lot?->heat_no,
                'spec_value'              => $l->lot?->spec_value !== null ? (float) $l->lot->spec_value : null,
                'warehouse_name'          => $l->warehouse?->warehouse_name,
                'order_no'                => $l->purchaseOrderLine?->order?->order_no,
                'qty'                     => (float) $l->qty,
                'po_qty'                  => $l->purchaseOrderLine ? (float) $l->purchaseOrderLine->qty : null,   // 발주 수량 ( 직접 입고면 null )
                'pass_qty'                => (float) $l->pass_qty,
                'fail_qty'                => (float) $l->fail_qty,
                'insp_mode'               => $l->insp_mode,
                'line_status'             => $l->line_status,
                'has_inspection'          => $l->insp_mode !== 'NONE',
                // 다른 품목 입고 ( 12-02 ) — 발주 품목과 다르면 그 발주 품목 · 메모
                'other_of'                => $this->receipts->isOtherItem($l) ? \MesCore\Config\Models\Item::labelOf($l->purchaseOrderLine->item) : null,
                'remark'                  => $l->remark,
            ])->values()->all(),
        ];
    }
}
