<?php

namespace MesCore\Shipment\Controllers;

use MesCore\Http\Controller;
use MesCore\Http\Concerns\SearchesKeyword;
use MesCore\Http\Concerns\RespondsWithList;
use MesCore\Config\Models\Partner;
use MesCore\Order\Models\SalesOrderLine;
use MesCore\Shipment\Models\Invoice;
use MesCore\Shipment\Services\InvoiceService;
use MesCore\Config\Services\SiteConfigService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

// 거래명세서 ( 7003 ) — docs/screens/60-출하.md §9 · 11-30 : 명세서를 저장한다 ( InvoiceService )
//   목록 = 저장된 명세서 ( 출하 자동 · 직접 발행 ) / [+ 명세서 발행] · 행 클릭 = 고치기( InvoiceForm ) / [미리보기 · 인쇄] → InvoicePreview( sheets )
//   권한 : 보기 · 인쇄 = 읽기 · 발행 · 고치기 · 되돌리기 = 쓰기 · 삭제( 직접 발행만 ) = 삭제
class InvoiceController extends Controller {
    use SearchesKeyword;
    use RespondsWithList;

    private const SORTABLE = ['trade_date', 'invoice_no', 'total'];

    public function __construct(private InvoiceService $invoices, private SiteConfigService $site) {}

    protected function listTieBreaker(): ?string {
        return 'invoice_idx';
    }

    public function list(Request $request) {
        $v = $request->validate([
            'from'        => 'nullable|date_format:Y-m-d',
            'to'          => 'nullable|date_format:Y-m-d|after_or_equal:from',
            'keyword'     => 'nullable|string|max:100',
            'partner_idx' => 'nullable|integer',
            'source'      => ['nullable', Rule::in(array_keys(Invoice::SOURCES))],
            'status'      => ['nullable', Rule::in(array_keys(Invoice::STATUSES))],
        ], [], ['from' => '시작일', 'to' => '종료일']);

        $query = Invoice::query()->with(['partner:partner_idx,partner_name', 'lines', 'shipment:shipment_idx,shipment_no'])
            ->orderByDesc('trade_date')->orderByDesc('invoice_idx');
        if (!empty($v['from']))        $query->where('trade_date', '>=', $v['from']);
        if (!empty($v['to']))          $query->where('trade_date', '<=', $v['to']);
        if (!empty($v['partner_idx'])) $query->where('partner_idx', $v['partner_idx']);
        if (!empty($v['source']))      $query->where('source', $v['source']);
        if (!empty($v['status']))      $query->where('status', $v['status']);
        $this->applyKeyword($query, $v['keyword'] ?? null, [
            'invoice_no'   => fn ($q, $kw) => $q->where('invoice_no', 'like', $kw),
            'partner_name' => fn ($q, $kw) => $q->whereHas('partner', fn ($r) => $r->where('partner_name', 'like', $kw)),
            'item_code'    => fn ($q, $kw) => $q->whereHas('lines', fn ($r) => $r->where('item_code', 'like', $kw)),
            'item_name'    => fn ($q, $kw) => $q->whereHas('lines', fn ($r) => $r->where('item_name', 'like', $kw)),
            'shipment_no'  => fn ($q, $kw) => $q->whereHas('shipment', fn ($r) => $r->where('shipment_no', 'like', $kw)),
        ]);

        return $this->listResponse($request, $query, self::SORTABLE, 'invoices', function (Invoice $i) {
            $first = $i->lines->first();
            $more  = $i->lines->count() > 1 ? ' 외 ' . ($i->lines->count() - 1) . '건' : '';
            return [
                'invoice_idx'  => $i->invoice_idx,
                'invoice_no'   => $i->invoice_no,
                'source'       => $i->source,
                'shipment_no'  => $i->shipment?->shipment_no,
                'trade_date'   => $i->trade_date?->toDateString(),
                'partner_name' => $i->partner?->partner_name,
                'item_label'   => $first ? trim(($first->item_code ? "{$first->item_code} " : '') . $first->item_name) . $more : '',
                'supply'       => (float) $i->supply,
                'tax'          => (float) $i->tax,
                'total'        => (float) $i->total,
                'status'       => $i->status,
                'remark'       => $i->remark,
            ];
        });
    }

    public function formData() {
        return response()->json([
            'partners'    => Partner::where('is_customer', 'Y')->orderBy('partner_name')->forPicker()->get(),
            'vats'        => collect(Invoice::VATS)->map(fn ($l, $k) => ['value' => $k, 'label' => $l])->values(),
            'default_vat' => $this->invoices->defaultVat(),
            'rounding'    => $this->invoices->rounding(),
            'today'       => now()->toDateString(),
        ]);
    }

    public function show(int $invoiceIdx) {
        $i = Invoice::with(['lines', 'partner:partner_idx,partner_name', 'shipment:shipment_idx,shipment_no'])->find($invoiceIdx) ?? abort(404, '명세서를 찾을 수 없습니다.');
        return response()->json(['invoice' => $this->toForm($i)]);
    }

    // 직접 발행 · 고치기 ( 출하 명세서도 )
    public function save(Request $request) {
        $v = $request->validate([
            'invoice_idx'        => 'nullable|integer',
            'partner_idx'        => 'required|integer',
            'trade_date'         => 'required|date_format:Y-m-d',
            'vat'                => ['required', Rule::in(array_keys(Invoice::VATS))],
            'receiver_address'   => 'nullable|string|max:200',
            'receiver_tel'       => 'nullable|string|max:50',
            'remark'             => 'nullable|string|max:1000',
            'lines'              => 'required|array|min:1|max:300',
            'lines.*.item_idx'   => 'required|integer',   // 품목을 꼭 고른다 ( 11-30 )
            'lines.*.qty'        => 'required|numeric|min:-999999999999|max:999999999999',
            'lines.*.unit_price' => 'nullable|numeric|min:0|max:999999999999',
            'lines.*.remark'     => 'nullable|string|max:200',
            'lines.*.sales_order_line_idx' => 'nullable|integer',   // 수주에서 가져온 줄 ( 11-30 )
        ], ['lines.required' => '품목을 하나 이상 넣으세요.'], [
            'partner_idx' => '고객사', 'trade_date' => '거래일자', 'vat' => '과세', 'lines.*.item_idx' => '품목', 'lines.*.qty' => '수량', 'lines.*.unit_price' => '단가',
        ]);
        $inv = !empty($v['invoice_idx']) ? (Invoice::find($v['invoice_idx']) ?? abort(404, '명세서를 찾을 수 없습니다.')) : null;
        $saved = $this->invoices->save($v, $inv);
        return response()->json(['message' => 'Success', 'invoice' => $this->toForm($saved->load('shipment:shipment_idx,shipment_no'))]);
    }

    // [출하 기준으로 되돌리기]
    public function reset(Request $request) {
        $v   = $request->validate(['invoice_idx' => 'required|integer']);
        $inv = Invoice::find($v['invoice_idx']) ?? abort(404, '명세서를 찾을 수 없습니다.');
        $saved = $this->invoices->resetFromShipment($inv);
        return response()->json(['message' => 'Success', 'invoice' => $this->toForm($saved->load('shipment:shipment_idx,shipment_no'))]);
    }

    // 삭제 — 직접 발행만 ( 출하 명세서는 건너뛰고 알린다 )
    public function delete(Request $request) {
        $v = $request->validate(['invoice_idxs' => 'required|array|min:1|max:200', 'invoice_idxs.*' => 'integer']);
        $list = Invoice::whereIn('invoice_idx', $v['invoice_idxs'])->get();
        $manual = $list->where('source', 'MANUAL');
        DB::transaction(fn () => $manual->each(fn (Invoice $i) => $this->invoices->delete($i)));
        return response()->json(['message' => 'Success', 'deleted' => $manual->count(), 'skipped' => $list->count() - $manual->count()]);
    }

    // [+ 수주 품목 가져오기] — 그 고객사의 확정 수주 · 열린 줄 ( 품목 · 남은 수량 · 단가 — 명세서에는 품목만 들어간다 )
    public function soLines(Request $request) {
        $v = $request->validate(['partner_idx' => 'required|integer', 'keyword' => 'nullable|string|max:100']);
        $lines = SalesOrderLine::with(['order:sales_order_idx,order_no,order_date,partner_idx,customer_po_no,status', 'item:item_idx,item_code,item_name,spec,spec_unit'])
            ->whereHas('order', fn ($q) => $q->where('partner_idx', $v['partner_idx'])->where('status', 'CONFIRMED'))
            ->where('line_status', 'OPEN')
            ->when($v['keyword'] ?? null, function ($q, $kw) {
                $like = '%' . addcslashes($kw, '%_\\') . '%';
                $q->where(fn ($w) => $w->whereHas('order', fn ($o) => $o->where('order_no', 'like', $like)->orWhere('customer_po_no', 'like', $like))
                    ->orWhereHas('item', fn ($i) => $i->where('item_code', 'like', $like)->orWhere('item_name', 'like', $like)));
            })
            ->orderBy('due_date')->orderBy('sales_order_line_idx')->limit(300)->get();
        return response()->json(['lines' => $lines->map(fn (SalesOrderLine $l) => [
            'sales_order_line_idx' => $l->sales_order_line_idx,
            'order_no'   => $l->order?->order_no,
            'line_no'    => $l->line_no,
            'customer_po_no' => $l->order?->customer_po_no,
            'due_date'   => $l->due_date?->toDateString(),
            'item_idx'   => $l->item_idx,
            'item_code'  => $l->item?->item_code,
            'item_name'  => $l->item?->item_name,
            'item_spec'  => $l->item?->spec,
            'unit'       => $l->item?->spec_unit,
            'qty'        => (float) $l->qty,
            'remaining'  => max(0, (float) $l->qty - $l->closedQty()),   // 12-14 : 현물 전환분 뺌
            'unit_price' => (float) ($l->unit_price ?? 0),
        ])->values()]);
    }

    // 인쇄 데이터 : 고른 명세서마다 한 장 ( ids ) · 출하 창 [거래명세서] 는 shipment_ids + 공급자 직인 · 로고( data URI )
    //   merge=1 : 같은 고객사는 한 문서로 ( 인쇄만 )
    public function sheets(Request $request) {
        $v = $request->validate([
            'ids' => 'nullable|array|max:200', 'ids.*' => 'integer',
            'shipment_ids' => 'nullable|array|max:200', 'shipment_ids.*' => 'integer',
            'merge' => 'nullable|boolean',
        ]);
        $q = Invoice::with(['partner', 'lines']);
        if (!empty($v['shipment_ids'])) $q->whereIn('shipment_idx', $v['shipment_ids']);
        else $q->whereIn('invoice_idx', $v['ids'] ?? [0]);
        $docs = $q->orderBy('trade_date')->orderBy('invoice_idx')->get()->map(fn (Invoice $i) => $this->invoices->doc($i))->values()->all();
        if ($request->boolean('merge')) {
            $docs = $this->invoices->merge($docs);
        }
        $docs = array_map(function ($d) { unset($d['_lines']); return $d; }, $docs);
        return response()->json(['docs' => $docs, 'images' => ['seal' => $this->site->imageDataUri('seal'), 'logo' => $this->site->imageDataUri('logo')]]);
    }

    private function toForm(Invoice $i): array {
        return [
            'invoice_idx'      => $i->invoice_idx,
            'invoice_no'       => $i->invoice_no,
            'source'           => $i->source,
            'shipment_idx'     => $i->shipment_idx,
            'shipment_no'      => $i->shipment?->shipment_no,
            'partner_idx'      => $i->partner_idx,
            'partner_name'     => $i->partner?->partner_name,
            'trade_date'       => $i->trade_date?->toDateString(),
            'vat'              => $i->vat,
            'receiver_address' => $i->receiver_address,
            'receiver_tel'     => $i->receiver_tel,
            'remark'           => $i->remark,
            'status'           => $i->status,
            'supply'           => (float) $i->supply,
            'tax'              => (float) $i->tax,
            'total'            => (float) $i->total,
            'lines'            => $i->lines->map(fn ($l) => [
                'item_idx' => $l->item_idx, 'sales_order_line_idx' => $l->sales_order_line_idx, 'item_code' => $l->item_code, 'item_name' => $l->item_name, 'item_spec' => $l->item_spec, 'unit' => $l->unit,
                'qty' => (float) $l->qty, 'unit_price' => (float) $l->unit_price, 'supply' => (float) $l->supply, 'tax' => (float) $l->tax, 'remark' => $l->remark,
            ])->values(),
        ];
    }
}
