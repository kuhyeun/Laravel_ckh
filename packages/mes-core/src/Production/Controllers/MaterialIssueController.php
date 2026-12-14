<?php

namespace MesCore\Production\Controllers;

use MesCore\Http\Controller;
use MesCore\Http\Concerns\SearchesKeyword;
use MesCore\Http\Concerns\RespondsWithList;
use MesCore\Auth\Models\User;
use MesCore\Config\Models\Warehouse;
use MesCore\Production\Models\WorkOrder;
use MesCore\Production\Services\MaterialIssueService;
use MesCore\Stock\Models\StockTxnLine;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

// 자재출고 ( INV-03 · 자재관리 > 출고관리 ) — docs/screens/50-생산.md §10 ~ §17
//   왼쪽 작업지시( 대기 · 진행 · [완료 포함] ) → 오른쪽 자재 줄마다 계산 소요 · LOT 채움 → 출고 / 아래 출고 이력 → 줄 취소
//   반납 ( §15-1 ) : 출고한 LOT 그대로 창고로 — 완료 · 취소된 줄도. 반납 이력 → 반납 취소
class MaterialIssueController extends Controller {
    use SearchesKeyword;
    use RespondsWithList;

    private const SORTABLE = ['wo_no', 'start_date', 'due_date'];

    public function __construct(private MaterialIssueService $issues) {}

    // 열 정렬 때 같은 값( 같은 품목 · 같은 착수일 )이면 지시 순 — 페이지마다 순서가 흔들리지 않게
    protected function listTieBreaker(): ?string {
        return 'work_order_idx';
    }

    // 정렬 열 : 품목( 품번 ) · 규격 · 재질은 품목 표에서 ( 11-25 — 목록은 조인 없이 item 관계로 읽는다 )
    private function sortable(): array {
        $item = fn (string $col) => DB::table('item')->whereColumn('item.item_idx', 'work_order.item_idx')->select("item.{$col}");
        return [...self::SORTABLE, 'item_code' => $item('item_code'), 'item_spec' => $item('spec'), 'item_material' => $item('material')];
    }

    // 작업지시 목록 : 착수 예정 기간 + 검색어( 지시번호 · 품번 · 품명 · LOT ) + 출고 상태( NONE 미출고 / SOME 출고 있음 )
    public function list(Request $request) {
        $v = $request->validate([
            'from'         => 'nullable|date_format:Y-m-d',
            'to'           => 'nullable|date_format:Y-m-d|after_or_equal:from',
            'keyword'      => 'nullable|string|max:100',
            'issue_status' => 'nullable|in:NONE,SOME,EXTRA',   // EXTRA = BOM 외 자재를 낸 지시 ( 11-13 )
            'include_done' => 'nullable|boolean',
        ], [], ['from' => '시작일', 'to' => '종료일']);

        // 출고한 자재 = 주 자재 또는 그 대체 자재를 낸 주 자재 줄
        $has = fn ($q) => $q->where(fn ($w) => $w->where('issued_qty', '>', 0)->orWhereHas('substitutes', fn ($r) => $r->where('issued_qty', '>', 0)));

        $query = WorkOrder::query()
            ->with(['item:item_idx,item_code,item_name,spec,material,spec_unit', 'lot:lot_idx,lot_no,lot_title'])
            ->withCount(['materials', 'materials as issued_count' => $has,
                'materials as extra_count' => fn ($q) => $q->where('is_extra', 'Y')->where('issued_qty', '>', 0)])
            ->whereIn('status', filter_var($v['include_done'] ?? false, FILTER_VALIDATE_BOOLEAN) ? ['WAIT', 'RUN', 'DONE'] : ['WAIT', 'RUN'])   // 완료 포함 = 남은 자재 반납
            ->orderBy('start_date')->orderBy('work_order_idx');

        if (!empty($v['from'])) $query->where('start_date', '>=', $v['from']);
        if (!empty($v['to']))   $query->where('start_date', '<=', $v['to']);

        if (($v['issue_status'] ?? '') === 'NONE') $query->whereDoesntHave('materials', $has);
        if (($v['issue_status'] ?? '') === 'SOME') $query->whereHas('materials', $has);
        if (($v['issue_status'] ?? '') === 'EXTRA') $query->whereHas('materials', fn ($q) => $q->where('is_extra', 'Y')->where('issued_qty', '>', 0));
        $this->applyKeyword($query, $v['keyword'] ?? null, [
            'wo_no'     => fn ($q, $kw) => $q->where('wo_no', 'like', $kw),
            'item_code' => fn ($q, $kw) => $q->whereHas('item', fn ($r) => $r->where('item_code', 'like', $kw)),
            'item_name' => fn ($q, $kw) => $q->whereHas('item', fn ($r) => $r->where('item_name', 'like', $kw)),
            'lot_no'    => fn ($q, $kw) => $q->whereHas('lot', fn ($r) => \MesCore\Stock\Models\Lot::whereNoLike($r, $kw, '')),
        ]);

        return $this->listResponse($request, $query, $this->sortable(), 'orders', fn (WorkOrder $w) => [
            'work_order_idx'  => $w->work_order_idx,
            'wo_no'           => $w->wo_no,
            'item_code'       => $w->item?->item_code,
            'item_name'       => $w->item?->item_name,
            'item_spec'       => $w->item?->spec,
            'item_material'   => $w->item?->material,
            'spec_unit'       => $w->item?->spec_unit,
            'target_qty'      => (float) $w->target_qty,
            'lot_no'          => $w->lot?->lot_no,
            'start_date'      => $w->start_date?->toDateString(),
            'due_date'        => $w->due_date?->toDateString(),
            'status'          => $w->status,
            'materials_count' => $w->materials_count,
            'issued_count'    => $w->issued_count,
            'extra_count'     => $w->extra_count,
        ]);
    }

    // 지시 하나의 출고 계획 ( 자재 줄 · 계산 과정 · 후보 LOT · 기본 채움 )
    public function plan(int $woIdx) {
        $wo = $this->find($woIdx);
        return response()->json([
            'order' => [
                'work_order_idx' => $wo->work_order_idx,
                'wo_no'          => $wo->wo_no,
                'status'         => $wo->status,
                'item_code'      => $wo->item?->item_code,
                'item_name'      => $wo->item?->item_name,
                'item_spec'      => $wo->item?->spec,
                'item_material'  => $wo->item?->material,
                'spec_unit'      => $wo->item?->spec_unit,
                'target_qty'     => (float) $wo->target_qty,
                'lot_no'         => $wo->lot?->lot_no,
                'start_date'     => $wo->start_date?->toDateString(),
            ],
            'materials' => $this->issues->plan($wo),
            'extra_allowed' => $this->issues->extraAllowed(),   // [+ 자재 추가] ( BOM 외 자재 · 11-13 )
            'scan_allowed'  => $this->issues->scanAllowed(),    // 입력 방식 [ BOM 입력 | 바코드 스캔 ] ( 11-18 )
            'now'       => now()->format('Y-m-d\TH:i'),
        ]);
    }

    // 지시의 출고 이력 ( 줄 단위 · 최근 먼저 )
    public function history(int $woIdx) {
        $wo    = $this->find($woIdx);
        $lines = StockTxnLine::with(['txn', 'item:item_idx,item_code,item_name,spec,material,spec_unit', 'lot', 'warehouse:warehouse_idx,warehouse_name'])
            ->where('work_order_idx', $wo->work_order_idx)
            ->whereHas('txn', fn ($q) => $q->where('txn_type', MaterialIssueService::TXN_TYPE))
            ->orderByDesc('stock_txn_line_idx')->get();
        $users = User::namesFor($lines->pluck('txn.create_account_idx'));
        // BOM 외 자재 줄로 나간 출고 ( 11-13 )
        $extra = \MesCore\Production\Models\WorkOrderMaterial::where('work_order_idx', $wo->work_order_idx)->where('is_extra', 'Y')
            ->pluck('extra_reason', 'work_order_material_idx');
        $back  = $this->cancelInfo($wo->work_order_idx, $lines);
        $rows  = $lines
            ->map(fn (StockTxnLine $l) => ($back[$l->stock_txn_line_idx] ?? ['returned_qty' => 0.0, 'can_cancel' => false, 'cancel_block' => null]) + [
                'is_extra'           => $extra->has($l->work_order_material_idx),
                'extra_reason'       => $extra->get($l->work_order_material_idx),
                'stock_txn_line_idx' => $l->stock_txn_line_idx,
                'stock_txn_idx'      => $l->stock_txn_idx,   // 일시 수정 = 전표 단위 ( 11-25 )
                'is_subcon'          => (bool) ($l->txn?->subcon_issue_idx || $l->txn?->subcon_order_line_idx),
                'txn_no'             => $l->txn?->txn_no,
                'occurred_at'        => substr((string) $l->txn?->occurred_at, 0, 16),
                'item_code'          => $l->item?->item_code,
                'item_name'          => $l->item?->item_name,
                'item_spec'          => $l->item?->spec,
                'item_material'      => $l->item?->material,
                'spec_unit'          => $l->item?->spec_unit,
                'lot_no'             => $l->lot?->lot_no,
                'spec_value'         => $l->lot?->spec_value !== null ? (float) $l->lot->spec_value : null,
                'warehouse_name'     => $l->warehouse?->warehouse_name,
                'qty'                => (float) $l->qty,
                'consumed_qty'       => (float) $l->consumed_qty,
                'status'             => $l->line_status,
                'remark'             => $l->txn?->remark,
                'user_name'          => $users[$l->txn?->create_account_idx] ?? '',
            ]);
        return response()->json(['rows' => $rows]);
    }

    /**
     * 출고 줄마다 반납 · 취소 가능 ( 12-14 · 반납해도 출고 이력엔 「출고」로만 보이고 취소가 왜 막히는지 몰랐다 )
     *   반납 수량은 LOT( 품목 · LOT ) 단위로만 있다 → 나중에 낸 출고 줄부터 나눠 붙인다 ( 반납도 마지막으로 낸 줄에 붙인다 — MaterialIssueService::returnMaterials )
     *   취소 가능 = 출고 취소와 같은 기준 : 그 LOT 의 보유 ≥ 출고 − 출고 때 사용처리한 몫
     * @return array<int, array{returned_qty:float, can_cancel:bool, cancel_block:?string}>  stock_txn_line_idx →
     */
    private function cancelInfo(int $woIdx, $lines): array {
        $stock = DB::table('wo_stock')->where('work_order_idx', $woIdx)->get(['item_idx', 'lot_idx', 'qty', 'returned_qty'])
            ->keyBy(fn ($s) => "{$s->item_idx}:{$s->lot_idx}");
        $left  = $stock->map(fn ($s) => (float) $s->returned_qty)->all();   // 아직 나눠 붙이지 않은 반납
        $out   = [];
        foreach ($lines as $l) {   // $lines 는 최근 줄부터
            if ($l->line_status !== 'DONE') {
                continue;
            }
            $key  = "{$l->item_idx}:{$l->lot_idx}";
            $ret  = min((float) $l->qty, max(0.0, $left[$key] ?? 0.0));
            $left[$key] = ($left[$key] ?? 0.0) - $ret;
            $held = (float) ($stock[$key]->qty ?? 0);
            $can  = $held + 0.000001 >= (float) $l->qty - (float) $l->consumed_qty;
            $out[$l->stock_txn_line_idx] = [
                'returned_qty' => round($ret, 6),
                'can_cancel'   => $can,
                'cancel_block' => $can ? null : ($ret > 0.000001
                    ? '반납된 자재입니다. 출고를 취소하려면 [반납] 탭에서 반납 취소를 먼저 하세요.'
                    : '이미 사용처리되어 출고를 취소할 수 없습니다.'),
            ];
        }
        return $out;
    }

    public function save(Request $request) {
        $data = $request->validate([
            'work_order_idx'                  => 'required|integer',
            'occurred_at'                     => 'required|date_format:Y-m-d\TH:i',
            'remark'                          => 'nullable|string|max:200',
            'lines'                           => 'required|array|min:1|max:500',
            'lines.*.work_order_material_idx' => 'required|integer',
            'lines.*.stock_balance_idx'       => 'required|integer',
            'lines.*.qty'                     => 'required|numeric|min:0|max:999999999999',
        ], [], ['occurred_at' => '출고일시', 'remark' => '비고', 'lines' => '출고 수량', 'lines.*.qty' => '출고 수량']);

        $wo = $this->find($data['work_order_idx']);
        try {
            [$txn, $warnings] = $this->issues->issue($wo, $data);
        } catch (ValidationException $e) {
            throw $e;
        } catch (\Throwable $e) {
            Log::error('자재출고 실패 : ' . $e->getMessage());
            return response()->json(['message' => 'Failed'], 500);
        }
        return response()->json(['message' => 'Success', 'warnings' => $warnings, 'txn_no' => $txn->txn_no]);
    }

    // BOM 외 자재 줄 더하기 ( [+ 자재 추가] · 11-13 ) — 출고는 그 뒤 save 로
    public function extraAdd(Request $request) {
        $v = $request->validate([
            'work_order_idx' => 'required|integer',
            'item_idx'       => 'required|integer',
            'reason'         => 'nullable|string|max:200',
        ], [], ['item_idx' => '자재', 'reason' => '사유']);
        $m = $this->issues->addExtra($this->find($v['work_order_idx']), (int) $v['item_idx'], $v['reason'] ?? null);
        return response()->json(['message' => 'Success', 'work_order_material_idx' => $m->work_order_material_idx]);
    }

    // 바코드 · QR 스캔 ( 11-18 ) — 찍은 번호의 LOT · 품목. 지시에 없는 자재면 BOM 외 줄로 더한다 ( 수량은 화면에서 )
    public function scan(Request $request) {
        $v = $request->validate([
            'work_order_idx' => 'required|integer',
            'barcode_no'     => 'required|string|max:100',
            'reason'         => 'nullable|string|max:200',
        ], [], ['barcode_no' => '바코드', 'reason' => '사유']);
        return response()->json($this->issues->scan($this->find($v['work_order_idx']), trim($v['barcode_no']), $v['reason'] ?? null));
    }

    // BOM 외 자재 줄 지우기 ( 출고한 적이 없는 줄만 )
    public function extraRemove(Request $request) {
        $v = $request->validate(['work_order_idx' => 'required|integer', 'work_order_material_idx' => 'required|integer']);
        $this->issues->removeExtra($this->find($v['work_order_idx']), (int) $v['work_order_material_idx']);
        return response()->json(['message' => 'Success']);
    }

    public function cancel(Request $request) {
        $data = $request->validate([
            'work_order_idx'        => 'required|integer',
            'stock_txn_line_idxs'   => 'required|array|min:1|max:200',
            'stock_txn_line_idxs.*' => 'integer',
        ]);
        $n = $this->issues->cancel($this->find($data['work_order_idx']), $data['stock_txn_line_idxs']);
        return response()->json(['message' => 'Success', 'canceled' => $n]);
    }

    // ---- 반납 ----

    // 반납할 수 있는 LOT · 반납 이력 · 창고 선택지
    public function returnPlan(int $woIdx) {
        $wo    = $this->find($woIdx);
        $lines = StockTxnLine::with(['txn', 'item:item_idx,item_code,item_name,spec,material,spec_unit', 'lot', 'warehouse:warehouse_idx,warehouse_name'])
            ->where('work_order_idx', $wo->work_order_idx)
            ->whereHas('txn', fn ($q) => $q->where('txn_type', MaterialIssueService::RETURN_TYPE))
            ->orderByDesc('stock_txn_line_idx')->get();
        $users = User::namesFor($lines->pluck('txn.create_account_idx'));
        $history = $lines
            ->map(fn (StockTxnLine $l) => [
                'stock_txn_line_idx' => $l->stock_txn_line_idx,
                'stock_txn_idx'      => $l->stock_txn_idx,   // 일시 수정 = 전표 단위 ( 11-25 )
                'is_subcon'          => (bool) ($l->txn?->subcon_issue_idx || $l->txn?->subcon_order_line_idx),
                'txn_no'             => $l->txn?->txn_no,
                'occurred_at'        => substr((string) $l->txn?->occurred_at, 0, 16),
                'item_code'          => $l->item?->item_code,
                'item_name'          => $l->item?->item_name,
                'item_spec'          => $l->item?->spec,
                'item_material'      => $l->item?->material,
                'spec_unit'          => $l->item?->spec_unit,
                'lot_no'             => $l->lot?->lot_no,
                'warehouse_name'     => $l->warehouse?->warehouse_name,
                'qty'                => (float) $l->qty,
                'status'             => $l->line_status,
                'remark'             => $l->txn?->remark,
                'user_name'          => $users[$l->txn?->create_account_idx] ?? '',
            ]);
        // 잔재 입고 이력 ( 다른 품목으로 · 11-12 )
        $left = StockTxnLine::with(['txn', 'item:item_idx,item_code,item_name,spec,material,spec_unit', 'lot', 'warehouse:warehouse_idx,warehouse_name'])
            ->where('work_order_idx', $wo->work_order_idx)
            ->whereHas('txn', fn ($q) => $q->where('txn_type', MaterialIssueService::LEFTOVER_TYPE))
            ->orderByDesc('stock_txn_line_idx')->get();
        $leftUsers = User::namesFor($left->pluck('txn.create_account_idx'));
        return response()->json([
            'status'     => $wo->status,
            'lots'       => $this->issues->returnPlan($wo),
            'history'    => $history,
            'leftovers'  => $left->map(fn (StockTxnLine $l) => [
                'stock_txn_line_idx' => $l->stock_txn_line_idx,
                'stock_txn_idx'      => $l->stock_txn_idx,   // 일시 수정 = 전표 단위 ( 11-25 )
                'is_subcon'          => (bool) ($l->txn?->subcon_issue_idx || $l->txn?->subcon_order_line_idx),
                'txn_no'             => $l->txn?->txn_no,
                'occurred_at'        => substr((string) $l->txn?->occurred_at, 0, 16),
                'item_code'          => $l->item?->item_code,
                'item_name'          => $l->item?->item_name,
                'item_spec'          => $l->item?->spec,
                'spec_unit'          => $l->item?->spec_unit,
                'lot_no'             => $l->lot?->lot_no,
                'source'             => $l->remark,   // "원 자재 품번 · LOT"
                'warehouse_name'     => $l->warehouse?->warehouse_name,
                'qty'                => (float) $l->qty,
                'status'             => $l->line_status,
                'user_name'          => $leftUsers[$l->txn?->create_account_idx] ?? '',
            ])->values(),
            'can_create_item' => app(\MesCore\Menu\Services\MenuPermissionService::class)->canPageForMe('Config/ItemManage', 'can_write'),
            'warehouses' => Warehouse::options(),
            'now'        => now()->format('Y-m-d\TH:i'),
        ]);
    }

    public function returnSave(Request $request) {
        $data = $request->validate([
            'work_order_idx'          => 'required|integer',
            'occurred_at'             => 'required|date_format:Y-m-d\TH:i',
            'remark'                  => 'nullable|string|max:200',
            'lines'                   => 'required|array|min:1|max:500',
            'lines.*.item_idx'        => 'required|integer',
            'lines.*.lot_idx'         => 'required|integer|min:0',
            'lines.*.qty'             => 'required|numeric|min:0|max:999999999999',
            'lines.*.warehouse_idx'   => 'required|integer',
            'lines.*.mode'            => 'nullable|string|max:20',
        ], [], ['occurred_at' => '반납일시', 'remark' => '비고', 'lines' => '반납 수량', 'lines.*.qty' => '반납 수량', 'lines.*.warehouse_idx' => '창고']);

        [$txn, $warnings] = $this->issues->returnMaterials($this->find($data['work_order_idx']), $data);
        return response()->json(['message' => 'Success', 'warnings' => $warnings, 'txn_no' => $txn->txn_no]);
    }

    public function returnCancel(Request $request) {
        $data = $request->validate([
            'work_order_idx'        => 'required|integer',
            'stock_txn_line_idxs'   => 'required|array|min:1|max:200',
            'stock_txn_line_idxs.*' => 'integer',
        ]);
        $n = $this->issues->returnCancel($this->find($data['work_order_idx']), $data['stock_txn_line_idxs']);
        return response()->json(['message' => 'Success', 'canceled' => $n]);
    }

    // 잔재 입고 ( 11-12 ) — 쓰고 남은 토막을 다른 품목으로 창고에 ( 원 자재 수량은 그대로 )
    public function leftoverSave(Request $request) {
        $data = $request->validate([
            'work_order_idx'          => 'required|integer',
            'occurred_at'             => 'required|date_format:Y-m-d\TH:i',
            'remark'                  => 'nullable|string|max:200',
            'lines'                   => 'required|array|min:1|max:100',
            'lines.*.source_item_idx' => 'required|integer',
            'lines.*.source_lot_idx'  => 'required|integer|min:0',
            'lines.*.item_idx'        => 'required|integer',
            'lines.*.qty'             => 'required|numeric|gt:0|max:999999999999',
            'lines.*.warehouse_idx'   => 'required|integer',
        ], ['lines.*.qty.gt' => '잔재 수량은 0보다 커야 합니다.'], [
            'occurred_at' => '입고일시', 'remark' => '비고', 'lines' => '잔재', 'lines.*.source_item_idx' => '원 자재',
            'lines.*.item_idx' => '잔재 품목', 'lines.*.qty' => '잔재 수량', 'lines.*.warehouse_idx' => '창고',
        ]);

        [$txn, $warnings] = $this->issues->leftoverIn($this->find($data['work_order_idx']), $data);
        return response()->json(['message' => 'Success', 'warnings' => $warnings, 'txn_no' => $txn->txn_no]);
    }

    public function leftoverCancel(Request $request) {
        $data = $request->validate([
            'work_order_idx'        => 'required|integer',
            'stock_txn_line_idxs'   => 'required|array|min:1|max:200',
            'stock_txn_line_idxs.*' => 'integer',
        ]);
        $n = $this->issues->leftoverCancel($this->find($data['work_order_idx']), $data['stock_txn_line_idxs']);
        return response()->json(['message' => 'Success', 'canceled' => $n]);
    }

    // 출고 · 반납 · 잔재 입고 일시 수정 ( 11-25 · 날짜만 ) — 전표 하나를 옮긴다 ( 같은 전표의 다른 줄도 )
    public function editDate(Request $request) {
        $data = $request->validate([
            'work_order_idx' => 'required|integer',
            'stock_txn_idx'  => 'required|integer',
        ]);
        $at = \MesCore\Support\DateEdit::dateTime($request->input('occurred_at'), 'occurred_at', '일시');

        [$txn, $warnings] = $this->issues->editDate($this->find($data['work_order_idx']), (int) $data['stock_txn_idx'], $at);
        return response()->json(['message' => "{$txn->txn_no} 의 일시를 고쳤습니다.", 'warnings' => $warnings]);
    }

    private function find(int $woIdx): WorkOrder {
        $wo = WorkOrder::with(['item', 'lot'])->find($woIdx);
        if (!$wo) {
            abort(404);
        }
        return $wo;
    }
}
