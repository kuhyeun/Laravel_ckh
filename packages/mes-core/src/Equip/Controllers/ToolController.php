<?php

namespace MesCore\Equip\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use MesCore\Auth\Models\User;
use MesCore\Basic\Models\SystemCode;
use MesCore\Config\Models\Equipment;
use MesCore\Config\Models\Item;
use MesCore\Config\Models\Warehouse;
use MesCore\Config\Services\CodeGenerator;
use MesCore\Equip\Models\ToolInfo;
use MesCore\Equip\Services\ToolStockService;
use MesCore\Http\Controller;
use MesCore\Config\Models\Partner;
use MesCore\Purchase\Models\PurchaseRequest;
use MesCore\Purchase\Services\PurchaseRequestService;

// 공구 관리 ( 11-30 · 설비관리 > 공구 관리 9003 — Equip/ToolManage )
//   공구 = 품목( 대분류 TOOL ) + tool_info · 수량으로만 관리 ( LOT 없음 )
//   목록 : 현재고( 모든 창고 합 ) · 적정 재고( item.safety_stock ) — 모자라면 short
//   입출고 이력 : 구매 입고( IN_PURCHASE ) · 공구 입고( TOOL_IN ) · 출고( TOOL_OUT )
//   삭제 = 미사용 ( 물리 삭제 없음 — 지난 전표가 가리킨다 )
//   주 구매처 ( item_partner.is_main ) — 공구는 품목관리에 안 나오므로 여기서 ( 발주 창의 「구매처가 다릅니다」 기준 )
//   구매요청 ( 3단계 ) : 요청 1건 = 공구 여러 개 → 구매관리 「공구 요청」 탭에서 발주 · 요청자는 발주 전이면 취소
//     목록의 요청 중 = 발주 전 남은 요청 수량 · 입고 예정 = 확정 · 미확정 발주의 덜 받은 수량
class ToolController extends Controller {
    use \MesCore\Http\Concerns\SearchesKeyword;
    use \MesCore\Http\Concerns\RespondsWithList;

    // 이력 종류 ( 화면 구분 )
    public const KINDS = ['IN_PURCHASE' => '구매 입고', ToolStockService::TXN_IN => '입고', ToolStockService::TXN_OUT => '출고'];

    public function __construct(private ToolStockService $stocks, private PurchaseRequestService $requests) {}

    // 등록 · 입출고 창 선택지
    public function formData() {
        return response()->json([
            'equipments'  => Equipment::where('is_use', 'Y')->orderBy('equipment_code')->get(['equipment_idx', 'equipment_code', 'equipment_name']),
            'warehouses'  => Warehouse::options(),
            'users'       => User::pickable()->orderBy('user_name')->get(['account_idx', 'user_id', 'user_name']),
            'in_reasons'  => ToolStockService::IN_REASONS,
            'out_reasons' => ToolStockService::OUT_REASONS,
            'me'          => User::pickableMe(),
            'partners'    => Partner::where('is_supplier', 'Y')->where('is_use', 'Y')->orderBy('partner_name')->forPicker()->get(),
        ]);
    }

    public function list(Request $request) {
        $v = $request->validate([
            'keyword'    => 'nullable|string|max:100',
            'tool_group' => 'nullable|string|max:100',
            'is_use'     => 'nullable|in:Y,N',
            'short_only' => 'nullable|in:0,1',
        ]);
        $rows = $this->baseQuery()
            ->tap(fn ($q) => $this->applyKeyword($q, $v['keyword'] ?? null, [
                'item_code' => fn ($q, $kw) => $q->where('i.item_code', 'like', $kw),
                'item_name' => fn ($q, $kw) => $q->where('i.item_name', 'like', $kw),
                'spec'      => fn ($q, $kw) => $q->where('i.spec', 'like', $kw),
                'location'  => fn ($q, $kw) => $q->where('t.location', 'like', $kw),
            ]))
            ->when($v['tool_group'] ?? null, fn ($q, $g) => $q->where('t.tool_group', $g))
            ->when($v['is_use'] ?? null, fn ($q, $u) => $q->where('i.is_use', $u))
            ->orderBy('i.item_code')
            ->get();

        $groups = SystemCode::where('system_code_group_key', 'TOOL_GROUP')->pluck('system_code_name', 'system_code_key');
        [$pending, $incoming] = $this->pendingOf($rows->pluck('item_idx')->all());
        $rows = $rows->map(fn ($r) => $this->toRow($r, $groups) + ['pending_qty' => $pending[$r->item_idx] ?? 0.0, 'incoming_qty' => $incoming[$r->item_idx] ?? 0.0]);
        if (($v['short_only'] ?? '0') === '1') {
            $rows = $rows->filter(fn ($r) => $r['short'])->values();
        }
        return response()->json(['rows' => $rows]);
    }

    // 상세 : 공구 + 창고별 재고 + 최근 입출고 20건
    public function show(int $itemIdx) {
        $r = $this->baseQuery()->where('i.item_idx', $itemIdx)->first() ?? abort(404, '공구를 찾을 수 없습니다.');
        $groups = SystemCode::where('system_code_group_key', 'TOOL_GROUP')->pluck('system_code_name', 'system_code_key');
        $balances = DB::table('stock_balance as b')->join('warehouse as w', 'w.warehouse_idx', '=', 'b.warehouse_idx')
            ->where('b.item_idx', $itemIdx)->where('b.qty', '<>', 0)
            ->groupBy('b.warehouse_idx', 'w.warehouse_name')->orderBy('w.warehouse_name')
            ->selectRaw('b.warehouse_idx, w.warehouse_name, SUM(b.qty) AS qty')->get()
            ->map(fn ($b) => ['warehouse_idx' => (int) $b->warehouse_idx, 'warehouse_name' => $b->warehouse_name, 'qty' => (float) $b->qty]);
        $recent = $this->historyQuery()->where('l.item_idx', $itemIdx)->orderByDesc('t.occurred_at')->orderByDesc('l.stock_txn_line_idx')->limit(20)->get()
            ->map(fn ($h) => $this->historyRow($h));

        return response()->json(['tool' => $this->toRow($r, $groups), 'balances' => $balances, 'recent' => $recent]);
    }

    // 등록 · 수정 — 공구코드를 비우면 자동( TL-0001 ) · 같은 품번은 품목 전체에서 하나
    public function save(Request $request) {
        $v = $request->validate([
            'item_idx'      => 'nullable|integer',
            'item_code'     => 'nullable|string|max:40',
            'item_name'     => 'required|string|max:100',
            'spec'          => 'nullable|string|max:100',
            'spec_unit'     => 'required|string|max:20',
            'safety_stock'  => 'nullable|numeric|min:0|max:999999999',
            'std_buy_price' => 'nullable|numeric|min:0|max:9999999999',
            'partner_idx'   => 'nullable|integer|exists:partner,partner_idx',
            'tool_group'    => 'nullable|string|max:100',
            'equipment_idx' => 'nullable|integer|exists:equipment,equipment_idx',
            'location'      => 'nullable|string|max:100',
            'remark'        => 'nullable|string|max:500',
            'is_use'        => 'required|in:Y,N',
        ], [], [
            'item_code' => '공구코드', 'item_name' => '공구명', 'spec' => '규격', 'spec_unit' => '단위', 'safety_stock' => '적정 재고',
            'std_buy_price' => '구매 단가', 'partner_idx' => '주 구매처', 'tool_group' => '분류', 'equipment_idx' => '주 사용 설비', 'location' => '보관 위치', 'remark' => '비고',
        ]);

        $item = !empty($v['item_idx']) ? Item::whereKey($v['item_idx'])->where('item_type', Item::TYPE_TOOL)->first() : new Item();
        if (!$item) abort(404, '공구를 찾을 수 없습니다.');

        $code = trim((string) ($v['item_code'] ?? ''));
        if ($code === '') {
            $code = $item->exists ? $item->item_code : CodeGenerator::item(Item::TYPE_TOOL, null);
        }
        if (Item::where('item_code', $code)->when($item->exists, fn ($q) => $q->whereKeyNot($item->item_idx))->exists()) {
            throw ValidationException::withMessages(['item_code' => ['이미 쓰는 품번입니다. ( 품목 · 공구 전체에서 하나 )']]);
        }

        $item = DB::transaction(function () use ($item, $v, $code) {
            $item->fill([
                'item_code'     => $code,
                'item_name'     => $v['item_name'],
                'item_type'     => Item::TYPE_TOOL,
                'item_kind'     => Item::TYPE_TOOL,
                'spec'          => $v['spec'] ?? null,
                'spec_unit'     => $v['spec_unit'],
                'safety_stock'  => $v['safety_stock'] ?? 0,
                'std_buy_price' => $v['std_buy_price'] ?? 0,
                'is_use'        => $v['is_use'],
            ]);
            if (!$item->exists) $item->serial_use = 'N';
            $item->save();
            ToolInfo::updateOrCreate(['item_idx' => $item->item_idx], [
                'tool_group'    => ($v['tool_group'] ?? null) ?: null,
                'equipment_idx' => $v['equipment_idx'] ?? null,
                'location'      => $v['location'] ?? null,
                'remark'        => $v['remark'] ?? null,
            ]);
            // 주 구매처 : 품목 거래처의 주 거래처 하나 ( 비우면 주 표시만 끈다 — 거래처 행은 남김 )
            DB::table('item_partner')->where('item_idx', $item->item_idx)->where('is_main', 'Y')
                ->when(!empty($v['partner_idx']), fn ($q) => $q->where('partner_idx', '<>', $v['partner_idx']))->update(['is_main' => 'N']);
            if (!empty($v['partner_idx'])) {
                $has = DB::table('item_partner')->where('item_idx', $item->item_idx)->where('partner_idx', $v['partner_idx']);
                if ((clone $has)->exists()) {
                    $has->update(['is_main' => 'Y', 'update_account_idx' => auth()->id()]);
                } else {
                    DB::table('item_partner')->insert(['item_idx' => $item->item_idx, 'partner_idx' => $v['partner_idx'], 'is_main' => 'Y', 'create_account_idx' => auth()->id() ?? 0]);
                }
            }
            return $item;
        });

        return response()->json(['message' => 'Success', 'tool' => ['item_idx' => $item->item_idx, 'item_code' => $item->item_code, 'item_name' => $item->item_name]]);
    }

    // 삭제 = 미사용
    public function delete(Request $request) {
        $v = $request->validate(['item_idxs' => 'required|array|min:1', 'item_idxs.*' => 'integer']);
        $changed = 0;
        Item::whereIn('item_idx', $v['item_idxs'])->where('item_type', Item::TYPE_TOOL)->where('is_use', 'Y')->get()
            ->each(function (Item $i) use (&$changed) { $i->is_use = 'N'; $i->save(); $changed++; });
        return response()->json(['message' => 'Success', 'changed' => $changed]);
    }

    // 입고 ( 구매 외 ) · 출고
    public function stockIn(Request $request)  { return $this->stockWrite($request, ToolStockService::TXN_IN); }
    public function stockOut(Request $request) { return $this->stockWrite($request, ToolStockService::TXN_OUT); }

    private function stockWrite(Request $request, string $type) {
        $reasons = $type === ToolStockService::TXN_IN ? ToolStockService::IN_REASONS : ToolStockService::OUT_REASONS;
        $v = $request->validate([
            'item_idx'      => 'required|integer',
            'warehouse_idx' => ['required', 'integer', Rule::exists('warehouse', 'warehouse_idx')->where('is_use', 'Y')],
            'qty'           => 'required|numeric|gt:0|max:999999999',
            'reason'        => ['required', Rule::in(array_keys($reasons))],
            'occurred_at'   => 'required|date',
            'equipment_idx' => 'nullable|integer|exists:equipment,equipment_idx',
            'worker_idx'    => 'nullable|integer|exists:account_member,account_idx',
            'remark'        => 'nullable|string|max:200',
        ], [], [
            'item_idx' => '공구', 'warehouse_idx' => '창고', 'qty' => '수량', 'reason' => '사유', 'occurred_at' => '일시',
            'equipment_idx' => '설비', 'worker_idx' => '작업자', 'remark' => '비고',
        ]);
        [$txn, $warnings] = $this->stocks->write($type, $v);
        return response()->json(['message' => 'Success', 'txn_no' => $txn->txn_no, 'warnings' => $warnings]);
    }

    public function cancel(Request $request) {
        $v = $request->validate(['stock_txn_idxs' => 'required|array|min:1|max:100', 'stock_txn_idxs.*' => 'integer']);
        $done = [];
        foreach (array_unique($v['stock_txn_idxs']) as $id) {
            $done[] = $this->stocks->cancel((int) $id)->txn_no;
        }
        return response()->json(['message' => 'Success', 'canceled' => $done]);
    }

    // 입출고 이력 ( 페이징 · 엑셀 )
    public function history(Request $request) {
        $v = $request->validate([
            'from'     => 'nullable|date',
            'to'       => 'nullable|date',
            'keyword'  => 'nullable|string|max:100',
            'kind'     => ['nullable', Rule::in(array_keys(self::KINDS))],
            'item_idx' => 'nullable|integer',
            'with_canceled' => 'nullable|in:0,1',
        ]);
        $q = $this->historyQuery()
            ->when($v['from'] ?? null, fn ($q, $d) => $q->where('t.occurred_at', '>=', $d . ' 00:00:00'))
            ->when($v['to'] ?? null, fn ($q, $d) => $q->where('t.occurred_at', '<=', $d . ' 23:59:59'))
            ->when($v['kind'] ?? null, fn ($q, $k) => $q->where('t.txn_type', $k))
            ->when($v['item_idx'] ?? null, fn ($q, $i) => $q->where('l.item_idx', $i))
            ->when(($v['with_canceled'] ?? '0') !== '1', fn ($q) => $q->where('l.line_status', '<>', 'CANCELED'))
            ->tap(fn ($q) => $this->applyKeyword($q, $v['keyword'] ?? null, [
                'item_code' => fn ($q, $kw) => $q->where('i.item_code', 'like', $kw),
                'item_name' => fn ($q, $kw) => $q->where('i.item_name', 'like', $kw),
                'txn_no'    => fn ($q, $kw) => $q->where('t.txn_no', 'like', $kw),
                'remark'    => fn ($q, $kw) => $q->where('l.remark', 'like', $kw),
            ]))
            ->orderByDesc('t.occurred_at')->orderByDesc('l.stock_txn_line_idx');

        return $this->listResponse($request, $q, [
            'occurred_at' => 't.occurred_at', 'txn_no' => 't.txn_no', 'item_code' => 'i.item_code', 'kind' => 't.txn_type',
        ], 'rows', fn ($h) => $this->historyRow($h));
    }

    // ---- 구매요청 ( 3단계 ) ----

    // 구매요청 내역 ( 공구 ) — 기본 : 전체 요청 · mine=1 이면 내 요청만
    public function requests(Request $request) {
        $v = $request->validate([
            'from'    => 'nullable|date', 'to' => 'nullable|date',
            'status'  => ['nullable', Rule::in(array_merge(['OPEN'], array_keys(PurchaseRequest::STATUSES)))],
            'mine'    => 'nullable|in:0,1',
            'keyword' => 'nullable|string|max:100',
        ]);
        $q = $this->requests->query('TOOL')
            ->when($v['from'] ?? null, fn ($q, $d) => $q->where('request_date', '>=', $d))
            ->when($v['to'] ?? null, fn ($q, $d) => $q->where('request_date', '<=', $d))
            ->when(($v['status'] ?? null) === 'OPEN', fn ($q) => $q->whereIn('status', ['REQUESTED', 'PARTIAL', 'ORDERED']))
            ->when(!empty($v['status']) && $v['status'] !== 'OPEN', fn ($q) => $q->where('status', $v['status']))
            ->when(($v['mine'] ?? '0') === '1', fn ($q) => $q->where('request_account_idx', auth()->id()))
            ->tap(fn ($q) => $this->applyKeyword($q, $v['keyword'] ?? null, [
                'request_no' => fn ($q, $kw) => $q->where('request_no', 'like', $kw),
                'item'       => fn ($q, $kw) => $q->whereHas('lines.item', fn ($i) => $i->where('item_code', 'like', $kw)->orWhere('item_name', 'like', $kw)),
                'reason'     => fn ($q, $kw) => $q->where('reason', 'like', $kw),
            ]));
        $ctx = [];
        return $this->listResponse($request, $q, ['request_no', 'request_date', 'need_date', 'status'], 'rows',
            function (PurchaseRequest $r) use (&$ctx) { return $this->requests->toRow($r, $ctx); }, function ($rows) use (&$ctx) { $ctx = $this->requests->prepare($rows); });
    }

    public function requestSave(Request $request) {
        $v = $request->validate([
            'need_date'       => 'nullable|date_format:Y-m-d',
            'reason'          => 'nullable|string|max:200',
            'lines'           => 'required|array|min:1|max:100',
            'lines.*.item_idx' => 'required|integer',
            'lines.*.qty'     => 'required|numeric|gt:0|max:999999999',
            'lines.*.remark'  => 'nullable|string|max:200',
        ], ['lines.required' => '공구를 하나 이상 넣으세요.', 'lines.*.qty.gt' => '수량은 0보다 커야 합니다.'],
           ['need_date' => '필요일', 'reason' => '요청 사유', 'lines.*.item_idx' => '공구', 'lines.*.qty' => '수량', 'lines.*.remark' => '비고']);
        $req = $this->requests->create($v, 'TOOL');
        app(\MesCore\Support\BizNotifier::class)->purchaseRequested($req);
        return response()->json(['message' => 'Success', 'request_no' => $req->request_no]);
    }

    public function requestCancel(Request $request) {
        $v = $request->validate(['purchase_request_idxs' => 'required|array|min:1|max:100', 'purchase_request_idxs.*' => 'integer']);
        return response()->json(['message' => 'Success', 'done' => $this->requests->cancel($v['purchase_request_idxs'])]);
    }

    /** 공구별 요청 중( 발주 전 남은 요청 ) · 입고 예정( 덜 받은 발주 ) */
    private function pendingOf(array $itemIdxs): array {
        if (!$itemIdxs) return [[], []];
        $lines = DB::table('purchase_request_line as l')->join('purchase_request as r', 'r.purchase_request_idx', '=', 'l.purchase_request_idx')
            ->whereIn('r.status', PurchaseRequest::OPEN_STATUSES)->whereIn('l.item_idx', $itemIdxs)
            ->get(['l.purchase_request_line_idx', 'l.item_idx', 'l.qty']);
        $ordered = $this->requests->orderedByLine($lines->pluck('purchase_request_line_idx')->all());
        $pending = [];
        foreach ($lines as $l) {
            $pending[$l->item_idx] = ($pending[$l->item_idx] ?? 0) + max(0, (float) $l->qty - ($ordered[$l->purchase_request_line_idx] ?? 0));
        }
        $incoming = DB::table('purchase_order_line as l')->join('purchase_order as o', 'o.purchase_order_idx', '=', 'l.purchase_order_idx')
            ->whereIn('o.status', ['DRAFT', 'CONFIRMED'])->where('l.line_status', 'OPEN')->whereIn('l.item_idx', $itemIdxs)
            ->groupBy('l.item_idx')->selectRaw('l.item_idx, SUM(GREATEST(l.qty - l.received_qty - (SELECT COALESCE(SUM(sl.pass_qty), 0) FROM stock_txn_line sl WHERE sl.purchase_order_line_idx = l.purchase_order_line_idx AND sl.line_status = \'DONE\' AND sl.item_idx != l.item_idx), 0)) AS q')->pluck('q', 'item_idx')   // 다른 품목 합격분 ( 12-02 )
            ->map(fn ($x) => (float) $x)->all();
        return [array_map(fn ($x) => round($x, 6), $pending), $incoming];
    }

    // ---- 쿼리 ----

    private function baseQuery() {
        $stock = DB::table('stock_balance')->groupBy('item_idx')->selectRaw('item_idx, SUM(qty) AS qty');
        return DB::table('item as i')
            ->leftJoin('tool_info as t', 't.item_idx', '=', 'i.item_idx')
            ->leftJoin('equipment as e', 'e.equipment_idx', '=', 't.equipment_idx')
            ->leftJoinSub($stock, 's', 's.item_idx', '=', 'i.item_idx')
            ->leftJoin('item_partner as ip', fn ($j) => $j->on('ip.item_idx', '=', 'i.item_idx')->where('ip.is_main', 'Y'))
            ->leftJoin('partner as p', 'p.partner_idx', '=', 'ip.partner_idx')
            ->where('i.item_type', Item::TYPE_TOOL)
            ->select('i.item_idx', 'i.item_code', 'i.item_name', 'i.spec', 'i.spec_unit', 'i.safety_stock', 'i.std_buy_price', 'i.is_use',
                't.tool_group', 't.equipment_idx', 'e.equipment_name', 't.location', 't.remark', 'ip.partner_idx', 'p.partner_name', DB::raw('COALESCE(s.qty, 0) AS stock_qty'));
    }

    private function toRow($r, $groups): array {
        $stock  = (float) $r->stock_qty;
        $safety = (float) $r->safety_stock;
        return [
            'item_idx' => (int) $r->item_idx, 'item_code' => $r->item_code, 'item_name' => $r->item_name, 'spec' => $r->spec, 'spec_unit' => $r->spec_unit,
            'tool_group' => $r->tool_group, 'tool_group_name' => $r->tool_group ? ($groups[$r->tool_group] ?? $r->tool_group) : null,
            'equipment_idx' => $r->equipment_idx ? (int) $r->equipment_idx : null, 'equipment_name' => $r->equipment_name,
            'location' => $r->location, 'remark' => $r->remark, 'is_use' => $r->is_use,
            'partner_idx' => $r->partner_idx ? (int) $r->partner_idx : null, 'partner_name' => $r->partner_name,
            'safety_stock' => $safety, 'std_buy_price' => (float) $r->std_buy_price, 'stock_qty' => $stock,
            'lack_qty' => $safety > 0 && $stock < $safety ? round($safety - $stock, 6) : 0,
            'short' => $safety > 0 && $stock < $safety,
        ];
    }

    private function historyQuery() {
        return DB::table('stock_txn_line as l')
            ->join('stock_txn as t', 't.stock_txn_idx', '=', 'l.stock_txn_idx')
            ->join('item as i', 'i.item_idx', '=', 'l.item_idx')
            ->leftJoin('tool_txn as tt', 'tt.stock_txn_line_idx', '=', 'l.stock_txn_line_idx')
            ->leftJoin('equipment as e', 'e.equipment_idx', '=', 'tt.equipment_idx')
            ->leftJoin('account_member as w', 'w.account_idx', '=', 'tt.worker_idx')
            ->leftJoin('account_member as c', 'c.account_idx', '=', 'l.create_account_idx')
            ->leftJoin('warehouse as wh', 'wh.warehouse_idx', '=', 'l.warehouse_idx')
            ->leftJoin('partner as p', 'p.partner_idx', '=', 't.partner_idx')
            ->where('i.item_type', Item::TYPE_TOOL)
            ->whereIn('t.txn_type', array_keys(self::KINDS))
            ->select('l.stock_txn_line_idx', 't.stock_txn_idx', 't.txn_no', 't.txn_type', 't.occurred_at', 'l.item_idx', 'i.item_code', 'i.item_name', 'i.spec',
                'i.spec_unit', 'l.qty', 'l.line_status', 'l.reason_code', 'l.remark', 'wh.warehouse_name', 'e.equipment_name', 'w.user_name as worker_name',
                'p.partner_name', 'c.user_name as created_by');
    }

    private function historyRow($h): array {
        $reason  = $h->txn_type === ToolStockService::TXN_OUT ? (ToolStockService::OUT_REASONS[$h->reason_code] ?? null)
            : ($h->txn_type === ToolStockService::TXN_IN ? (ToolStockService::IN_REASONS[$h->reason_code] ?? null) : null);
        $qty = (float) $h->qty;
        return [
            'stock_txn_line_idx' => (int) $h->stock_txn_line_idx, 'stock_txn_idx' => (int) $h->stock_txn_idx, 'txn_no' => $h->txn_no,
            'kind' => $h->txn_type, 'kind_label' => self::KINDS[$h->txn_type] ?? $h->txn_type, 'reason_label' => $reason,
            'occurred_at' => substr((string) $h->occurred_at, 0, 16), 'item_idx' => (int) $h->item_idx, 'item_code' => $h->item_code, 'item_name' => $h->item_name,
            'spec' => $h->spec, 'spec_unit' => $h->spec_unit, 'qty' => $qty, 'signed_qty' => $h->txn_type === ToolStockService::TXN_OUT ? -$qty : $qty,
            'warehouse_name' => $h->warehouse_name, 'equipment_name' => $h->equipment_name, 'worker_name' => $h->worker_name, 'partner_name' => $h->partner_name,
            'remark' => $h->remark, 'created_by' => $h->created_by, 'canceled' => $h->line_status === 'CANCELED',
            'cancelable' => $h->line_status !== 'CANCELED' && in_array($h->txn_type, [ToolStockService::TXN_IN, ToolStockService::TXN_OUT], true),
        ];
    }
}
