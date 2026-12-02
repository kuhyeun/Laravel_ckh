<?php

namespace MesCore\Stock\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use MesCore\Http\Controller;
use MesCore\Http\Concerns\RespondsWithList;
use MesCore\Http\Concerns\SearchesKeyword;
use MesCore\Stock\Models\Lot;
use MesCore\Stock\Models\StockTxn;
use MesCore\Stock\Models\StockTxnLine;
use MesCore\Stock\Services\StockCutService;

// 절단관리 ( Stock/StockCut · 12-02 · 기능 스위치 feature.cutting ) — 목록( 전표 + 줄 트리 ) · 자를 LOT 고르기 · 등록 · 취소
//   권한 : 조회 can_read / 등록 can_write / 취소 can_delete ( routes/stock.php )
class StockCutController extends Controller {
    use RespondsWithList, SearchesKeyword;

    public function __construct(private StockCutService $cuts) {}

    public function list(Request $request) {
        $v = $request->validate([
            'from'    => 'nullable|date_format:Y-m-d',
            'to'      => 'nullable|date_format:Y-m-d|after_or_equal:from',
            'status'  => 'nullable|in:DONE,CANCELED',
            'keyword' => 'nullable|string|max:100',
        ]);
        $query = StockTxn::query()->where('txn_type', StockCutService::TXN_TYPE)
            ->with(['lines.item:item_idx,item_code,item_name,spec,material,spec_unit', 'lines.lot:lot_idx,lot_no,lot_title,heat_no,spec_value',
                    'lines.warehouse:warehouse_idx,warehouse_name', 'creator:account_idx,user_id,user_name'])
            ->when($v['from'] ?? null, fn ($q, $d) => $q->where('occurred_at', '>=', $d . ' 00:00:00'))
            ->when($v['to'] ?? null, fn ($q, $d) => $q->where('occurred_at', '<=', $d . ' 23:59:59'))
            ->when($v['status'] ?? null, fn ($q, $s) => $q->where('status', $s))
            ->orderByDesc('occurred_at')->orderByDesc('stock_txn_idx');
        $this->applyKeyword($query, $v['keyword'] ?? null, [
            'txn_no'    => fn ($q, $like) => $q->where('txn_no', 'like', $like),
            'lot_no'    => fn ($q, $like) => $q->whereHas('lines.lot', fn ($l) => $l->where('lot_no', 'like', $like)->orWhere('lot_title', 'like', $like)),
            'item_code' => fn ($q, $like) => $q->whereHas('lines.item', fn ($i) => $i->where('item_code', 'like', $like)),
            'item_name' => fn ($q, $like) => $q->whereHas('lines.item', fn ($i) => $i->where('item_name', 'like', $like)),
            'cut_spec'  => fn ($q, $like) => $q->whereHas('lines', fn ($l) => $l->where('cut_spec', 'like', $like)),
        ]);
        return $this->listResponse($request, $query, ['txn_no', 'occurred_at'], 'cuts', fn (StockTxn $t) => $this->toRow($t));
    }

    // 자를 LOT 고르기 : 재고 있는 자재 LOT ( LOT × 창고 ) — 검색어 = LOT · 품번 · 품명 · Heat No
    public function lots(Request $request) {
        $v = $request->validate(['keyword' => 'nullable|string|max:100']);
        $show = Lot::showSql('l');
        $words = array_values(array_filter(preg_split('/\s+/u', trim((string) ($v['keyword'] ?? '')))));
        $rows = DB::table('stock_balance as b')
            ->join('lot as l', 'l.lot_idx', '=', 'b.lot_idx')
            ->join('item as i', 'i.item_idx', '=', 'b.item_idx')
            ->join('warehouse as w', 'w.warehouse_idx', '=', 'b.warehouse_idx')
            ->where('i.item_type', 'MATERIAL')->where('b.qty', '>', 0)
            ->when($words, function ($q) use ($words) {
                foreach ($words as $w) {
                    $like = '%' . addcslashes($w, '%_\\') . '%';
                    $q->where(fn ($o) => $o->where('l.lot_no', 'like', $like)->orWhere('l.lot_title', 'like', $like)->orWhere('l.heat_no', 'like', $like)
                        ->orWhere('i.item_code', 'like', $like)->orWhere('i.item_name', 'like', $like)->orWhere('i.spec', 'like', $like));
                }
            })
            ->orderBy('i.item_code')->orderBy('l.in_at')->orderBy('l.lot_idx')->limit(300)
            ->get(['b.stock_balance_idx', 'b.lot_idx', 'b.item_idx', 'b.warehouse_idx', 'b.qty', 'w.warehouse_name', DB::raw("{$show} as lot_no"),
                   'l.heat_no', 'l.spec_value', 'l.in_at', 'i.item_code', 'i.item_name', 'i.spec', 'i.material', 'i.spec_unit']);
        return response()->json(['rows' => $rows->map(fn ($r) => [
            'stock_balance_idx' => $r->stock_balance_idx, 'lot_idx' => $r->lot_idx, 'item_idx' => $r->item_idx, 'warehouse_idx' => $r->warehouse_idx,
            'warehouse_name' => $r->warehouse_name, 'qty' => (float) $r->qty, 'lot_no' => $r->lot_no, 'heat_no' => $r->heat_no,
            'spec_value' => $r->spec_value !== null ? (float) $r->spec_value : null, 'in_at' => $r->in_at ? substr((string) $r->in_at, 0, 10) : null,
            'item_code' => $r->item_code, 'item_name' => $r->item_name, 'item_spec' => $r->spec, 'item_material' => $r->material, 'spec_unit' => $r->spec_unit,
        ])->values()]);
    }

    public function formData() {
        return response()->json([
            'warehouses'      => \MesCore\Config\Models\Warehouse::options(),
            'now'             => now()->format('Y-m-d\TH:i'),
            // 결과 품목이 품목관리에 없을 때 [+ 새 자재 등록] ( 품목관리 쓰기 권한 )
            'can_create_item' => app(\MesCore\Menu\Services\MenuPermissionService::class)->canPageForMe('Config/ItemManage', 'can_write'),
            'lot_enabled'     => app(\MesCore\Stock\Services\LotService::class)->enabled(),
        ]);
    }

    public function save(Request $request) {
        $data = $request->validate([
            'stock_balance_idx'  => 'required|integer',
            'qty'                => 'required|numeric|gt:0|max:999999999999',
            'occurred_at'        => 'required|date_format:Y-m-d\TH:i',
            'warehouse_idx'      => 'nullable|integer',
            'remark'             => 'nullable|string|max:2000',
            'outputs'            => 'required|array|min:1|max:50',
            'outputs.*.item_idx' => 'required|integer',
            'outputs.*.qty'      => 'required|numeric|gt:0|max:999999999999',
            'outputs.*.cut_spec' => 'nullable|string|max:100',
            'outputs.*.remark'   => 'nullable|string|max:200',
        ], [
            'outputs.required'  => '절단해서 나온 품목을 하나 이상 넣으세요.',
            'outputs.min'       => '절단해서 나온 품목을 하나 이상 넣으세요.',
            'qty.gt'            => '자를 수량은 0보다 커야 합니다.',
            'outputs.*.qty.gt'  => '수량은 0보다 커야 합니다.',
        ], ['stock_balance_idx' => '자를 LOT', 'qty' => '자를 수량', 'occurred_at' => '절단 일시', 'outputs.*.item_idx' => '품목', 'outputs.*.qty' => '수량', 'outputs.*.cut_spec' => '절단 치수']);
        try {
            [$txn, $warnings] = $this->cuts->cut($data);
        } catch (ValidationException $e) {
            throw $e;
        } catch (\Throwable $e) {
            Log::error('절단 등록 실패 : ' . $e->getMessage());
            return response()->json(['message' => 'Failed'], 500);
        }
        return response()->json(['message' => 'Success', 'warnings' => $warnings, 'txn_no' => $txn->txn_no, 'stock_txn_idx' => $txn->stock_txn_idx,
            'lot_idxs' => $txn->lines()->where('pass_qty', '>', 0)->pluck('lot_idx')->map(fn ($x) => (int) $x)->values()]);
    }

    public function cancel(int $txnIdx) {
        $txn = $this->cuts->cancel($txnIdx);
        return response()->json(['message' => "{$txn->txn_no} 절단을 취소했습니다."]);
    }

    // 전표 = 머리 행 ( 원 LOT · 결과 요약 ) + 줄( 결과 LOT ) 트리
    private function toRow(StockTxn $t): array {
        $src  = $t->lines->first(fn (StockTxnLine $l) => (float) $l->pass_qty < 0);
        $outs = $t->lines->filter(fn (StockTxnLine $l) => (float) $l->pass_qty > 0)->values();
        $lot  = fn (?StockTxnLine $l) => $l?->lot ? ($l->lot->lot_title ?: $l->lot->lot_no) : null;
        $first = $outs->first();
        return [
            'stock_txn_idx' => $t->stock_txn_idx,
            'txn_no'        => $t->txn_no,
            'occurred_at'   => $t->occurred_at?->format('Y-m-d H:i'),
            'recorded_at'   => $t->recorded_at?->format('Y-m-d H:i'),
            'user_name'     => $t->creator?->user_name,
            'src_item'      => \MesCore\Config\Models\Item::labelOf($src?->item),
            'src_spec'      => $src?->item?->spec,
            'src_lot_no'    => $lot($src),
            'src_qty'       => $src ? -(float) $src->pass_qty : null,
            'src_unit'      => $src?->item?->spec_unit,
            'item_summary'  => $first ? \MesCore\Config\Models\Item::labelOf($first->item) . ($outs->count() > 1 ? ' 외 ' . ($outs->count() - 1) . '건' : '') : '',
            'cut_spec'      => $first?->cut_spec . ($outs->count() > 1 && $first?->cut_spec ? ' …' : ''),
            'out_count'     => $outs->count(),
            'status'        => $t->status,
            'remark'        => $t->remark,
            '_children'     => $outs->map(fn (StockTxnLine $l) => [
                'stock_txn_idx'  => $t->stock_txn_idx,
                'is_line'        => true,
                'txn_no'         => $t->txn_no,
                'line_no'        => $l->line_no,
                'item_summary'   => \MesCore\Config\Models\Item::labelOf($l->item),
                'item_spec'      => $l->item?->spec,
                'lot_idx'        => $l->lot_idx,
                'lot_no'         => $lot($l),
                'qty'            => (float) $l->pass_qty,
                'spec_unit'      => $l->item?->spec_unit,
                'cut_spec'       => $l->cut_spec,
                'warehouse_name' => $l->warehouse?->warehouse_name,
                'line_remark'    => $l->remark,
                'status'         => $t->status,
            ])->all(),
        ];
    }
}
