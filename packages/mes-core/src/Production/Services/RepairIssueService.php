<?php

namespace MesCore\Production\Services;

use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use MesCore\Config\Models\Item;
use MesCore\Order\Models\RepairLink;
use MesCore\Order\Models\SalesOrder;
use MesCore\Production\Models\WorkOrder;
use MesCore\Production\Models\WorkOrderMaterial;
use MesCore\Production\Models\WorkOrderOp;
use MesCore\Production\Models\WorkOrderOpRun;
use MesCore\Stock\Models\StockBalance;
use MesCore\Stock\Models\StockTxn;
use MesCore\Stock\Models\StockTxnLine;

/**
 * 현물수정 지시의 현물 자동 출고 ( 12-15 · 현물수정 재설계 2차 5단계 — docs/현물수정-재설계-2차.md §2-C )
 *
 *   현물수정 지시 = 담은 수주 줄이 현물수정 수주( order_type REPAIR )인 지시 · 현물 자재 = 그 지시 자재 중 현물품( item_kind REPAIR )
 *   대상 공정 = 현물 자재가 투입되는 공정 ( 자재에 공정이 없으면 첫 수량 공정 )
 *   기준 수량 = 그 지시의 수주 줄에 연결된 현물( repair_link ) 중 아직 출고되지 않은 수량 ( 연결 − issued_qty ) — 미연결 현물은 쓸 수 없다
 *
 *   시작( 작업 시작 ) : 기준 수량이 0 이면 막는다 ( assertCanStart )
 *   종료( 실적 저장 ) : 양품 + 불량 × 개당 > 기준 수량이면 막는다 ( check ) → 충분하면 연결을 입고가 이른 순으로 자동 출고 ( issue )
 *                       출고 = MaterialIssueService::issue ( 전표 ISSUE_WO · repair_run_idx = 실적 · 줄 repair_link_idx = 연결 ) · 연결 issued_qty +
 *                       LOT 재고 : 그 입고 줄의 LOT · 받은 창고 먼저 · 옮겼으면 다른 창고 ( 모자라면 막음 )
 *   종료 취소( 실적 취소 ) : 그 실적이 만든 출고를 취소 · 연결 issued_qty − ( cancelForRun )
 *   입고 취소 · 연결 해제 : 그 수주 줄의 지시에서 현물을 쓰는 공정이 작업 중( 시작 · 실적 저장 전 )이면 막는다 ( assertNotWorking · 12-16 )
 *   자재출고 화면 : 현물 자재 줄은 「종료 때 자동 출고」 표시만 · 수동 출고는 막는다 ( isAutoMaterial )
 */
class RepairIssueService {
    use \MesCore\Support\FormatsQty;

    private const EPS = 0.000001;

    // 현물수정 지시인가
    public function isRepairOrder(WorkOrder $wo): bool {
        return DB::table('work_order_source as s')
            ->join('sales_order_line as l', 'l.sales_order_line_idx', '=', 's.sales_order_line_idx')
            ->join('sales_order as o', 'o.sales_order_idx', '=', 'l.sales_order_idx')
            ->where('s.work_order_idx', $wo->work_order_idx)->where('o.order_type', SalesOrder::TYPE_REPAIR)->exists();
    }

    // 현물 자재 줄 ( 현물수정 지시가 아니면 null )
    public function material(WorkOrder $wo): ?WorkOrderMaterial {
        if (!$this->isRepairOrder($wo)) {
            return null;
        }
        return WorkOrderMaterial::where('work_order_idx', $wo->work_order_idx)
            ->whereIn('child_item_idx', Item::where('item_kind', Item::KIND_REPAIR)->select('item_idx'))
            ->orderBy('seq')->first();
    }

    // 자재출고 화면 · 수동 출고 막기 — 현물수정 지시의 현물 자재 줄인가
    public function isAutoMaterial(WorkOrder $wo, WorkOrderMaterial $m): bool {
        $auto = $this->material($wo);
        return $auto && (int) $auto->work_order_material_idx === (int) $m->work_order_material_idx;
    }

    // 현물 자재가 투입되는 공정
    public function inputOp(Collection $ops, WorkOrderMaterial $m): ?WorkOrderOp {
        return $m->work_order_op_idx
            ? $ops->firstWhere('work_order_op_idx', (int) $m->work_order_op_idx)
            : $ops->first(fn (WorkOrderOp $o) => $o->isQtyOp());
    }

    // 이 공정이 현물 자재를 쓰는 공정이면 그 자재 줄 ( 아니면 null )
    public function materialFor(WorkOrder $wo, Collection $ops, WorkOrderOp $op): ?WorkOrderMaterial {
        $m = $this->material($wo);
        return $m && (int) $this->inputOp($ops, $m)?->work_order_op_idx === (int) $op->work_order_op_idx ? $m : null;
    }

    // 아직 출고되지 않은 연결 — 입고가 이른 순 ( 잠그려면 $lock )
    public function openLinks(WorkOrder $wo, bool $lock = false): Collection {
        $lines = DB::table('work_order_source')->where('work_order_idx', $wo->work_order_idx)->pluck('sales_order_line_idx');
        $q = RepairLink::query()->select('repair_link.*')
            ->join('stock_txn_line as tl', 'tl.stock_txn_line_idx', '=', 'repair_link.stock_txn_line_idx')
            ->join('stock_txn as t', 't.stock_txn_idx', '=', 'tl.stock_txn_idx')
            ->whereIn('repair_link.sales_order_line_idx', $lines->all() ?: [0])
            ->whereRaw('repair_link.qty - repair_link.issued_qty > 0.000001')
            ->orderBy('t.occurred_at')->orderBy('repair_link.repair_link_idx');
        if ($lock) {
            $q->lockForUpdate();
        }
        return $q->get();
    }

    // 기준 수량 ( 자재 단위 ) = 연결 − 출고
    public function openQty(WorkOrder $wo): float {
        return round((float) $this->openLinks($wo)->sum(fn (RepairLink $l) => $l->openQty()), 6);
    }

    // [작업 시작] — 현물 자재를 쓰는 공정인데 연결된 현물이 없으면 막는다
    public function assertCanStart(WorkOrder $wo, Collection $ops, WorkOrderOp $op): void {
        if ($this->materialFor($wo, $ops, $op) && $this->openQty($wo) <= self::EPS) {
            throw ValidationException::withMessages(['op' => ["{$wo->wo_no} 에 연결된 현물이 없습니다. 현물수정관리 [현물 입고] 탭에서 현물을 이 현물수정 수주에 [연결]한 뒤 시작하세요."]]);
        }
    }

    /**
     * 입고 취소 · 연결 해제 전 확인 ( 12-16 ) — 현물은 실적을 저장할 때 출고되므로, 시작만 한 작업의 현물을 빼면 그 실적을 저장할 수 없다
     *   공정 줄을 잠가 [작업 시작]과 엇갈리지 않게 한다
     */
    public function assertNotWorking(array $orderLineIdxs, string $field): void {
        $wos = WorkOrder::whereIn('work_order_idx', DB::table('work_order_source')->whereIn('sales_order_line_idx', $orderLineIdxs ?: [0])->select('work_order_idx'))
            ->whereNotIn('status', ['DONE', 'CANCELED'])->orderBy('work_order_idx')->get();
        foreach ($wos as $wo) {
            if (!$m = $this->material($wo)) {
                continue;
            }
            $ops = WorkOrderOp::with('process')->where('work_order_idx', $wo->work_order_idx)->orderBy('seq')->lockForUpdate()->get();
            $op  = $this->inputOp($ops, $m);
            if ($op && DB::table('work_order_op_session')->where('work_order_op_idx', $op->work_order_op_idx)->where('status', 'OPEN')->exists()) {
                throw ValidationException::withMessages([$field => ["{$wo->wo_no} 에서 이 현물수정 수주의 작업이 진행 중입니다. 공정실적에서 그 작업을 종료하거나 취소한 뒤 다시 하세요."]]);
            }
        }
    }

    /**
     * 실적 저장 전 확인 — 현물 자재를 쓰는 공정이면 필요한 현물 수량 ( 아니면 null )
     *   양품 + 불량 × 개당 > 기준 수량이면 막는다
     */
    public function check(WorkOrder $wo, Collection $ops, WorkOrderOp $op, float $good, float $defect): ?float {
        $m = $this->materialFor($wo, $ops, $op);
        if (!$m) {
            return null;
        }
        $per  = \MesCore\Support\MaterialNeed::perUnit((float) $m->qty_per, $m->yield_qty) ?: 1.0;
        $need = round(($good + $defect) * $per, 6);
        $have = $this->openQty($wo);
        if ($need - $have > self::EPS) {
            throw ValidationException::withMessages(['qty' => [$have <= self::EPS
                ? "연결된 현물이 없습니다. 현물수정관리 [현물 입고] 탭에서 현물을 이 현물수정 수주에 [연결]하세요."
                : "양품 + 불량( {$this->num($good + $defect)} )이 연결된 현물( 남은 {$this->num($have)} )보다 많습니다. 현물을 더 연결하거나 수량을 줄이세요.",
            ]]);
        }
        return $need;
    }

    /**
     * 자동 출고 — 연결을 입고가 이른 순으로 ( 실적 저장 트랜잭션 안 · check 뒤 )
     * @return StockTxn 출고 전표 ( repair_run_idx 는 실적을 만든 뒤 setRun 으로 )
     */
    public function issue(WorkOrder $wo, Collection $ops, WorkOrderOp $op, float $need, Carbon $at): StockTxn {
        $m     = $this->materialFor($wo, $ops, $op);
        $left  = $need;
        $lines = [];
        $take  = [];
        foreach ($this->openLinks($wo, true) as $link) {
            if ($left <= self::EPS) {
                break;
            }
            $n    = min($link->openQty(), $left);
            $rcv  = StockTxnLine::with('lot:lot_idx,lot_no,lot_title')->find($link->stock_txn_line_idx);
            $rest = $n;
            // 그 LOT 의 재고 — 받은 창고 먼저 ( 옮겼으면 다른 창고 )
            $bals = StockBalance::where('item_idx', $rcv->item_idx)->where('lot_idx', (int) $rcv->lot_idx)->where('qty', '>', 0)
                ->orderByRaw('warehouse_idx = ? DESC', [(int) $rcv->warehouse_idx])->orderBy('stock_balance_idx')->lockForUpdate()->get();
            foreach ($bals as $b) {
                if ($rest <= self::EPS) {
                    break;
                }
                $q       = min((float) $b->qty, $rest);
                $lines[] = ['work_order_material_idx' => $m->work_order_material_idx, 'stock_balance_idx' => $b->stock_balance_idx, 'qty' => $this->str($q), 'repair_link_idx' => $link->repair_link_idx];
                $rest   -= $q;
            }
            if ($rest > self::EPS) {
                $no = $rcv->lot?->lot_no ?? '( LOT 없음 )';
                throw ValidationException::withMessages(['qty' => ["연결된 현물 {$no} 의 재고가 {$this->num($rest)} 모자랍니다. ( 다른 곳에 쓰거나 옮겼는지 재고를 확인하세요 )"]]);
            }
            $take[$link->repair_link_idx] = $n;
            $left -= $n;
        }
        if ($left > self::EPS) {
            throw ValidationException::withMessages(['qty' => ["연결된 현물이 {$this->num($left)} 모자랍니다. 새로고침하세요."]]);
        }

        [$txn] = app(MaterialIssueService::class)->issue($wo, [
            'occurred_at'  => $at->format('Y-m-d H:i:s'),
            'remark'       => "현물 자동 출고 {$wo->wo_no}",
            'lines'        => $lines,
            '_repair_auto' => true,
        ]);
        foreach ($take as $linkIdx => $n) {
            RepairLink::whereKey($linkIdx)->update(['issued_qty' => DB::raw('issued_qty + ' . $this->str($n))]);
        }
        return $txn;
    }

    public function setRun(StockTxn $txn, WorkOrderOpRun $run): void {
        $txn->repair_run_idx = $run->run_idx;
        $txn->save();
    }

    // 실적 취소 — 그 실적이 만든 현물 출고를 취소하고 연결의 출고 수량을 되돌린다
    public function cancelForRun(WorkOrder $wo, WorkOrderOpRun $run): void {
        $txnIdxs = StockTxn::where('txn_type', MaterialIssueService::TXN_TYPE)->where('repair_run_idx', $run->run_idx)->where('status', 'DONE')->pluck('stock_txn_idx');
        if ($txnIdxs->isEmpty()) {
            return;
        }
        $lines = StockTxnLine::whereIn('stock_txn_idx', $txnIdxs)->where('line_status', 'DONE')->get(['stock_txn_line_idx', 'item_idx', 'lot_idx', 'qty', 'consumed_qty', 'repair_link_idx']);
        // 이 실적이 쓴 현물이라 보유가 아니라 「사용」에 들어가 있다 ( 공정 시작 때 사용처리 ) — 모자란 보유만큼 줄의 사용분으로 돌려 출고 취소가 사용에서 빼게 한다
        $held = [];
        foreach ($lines as $line) {
            $key = "{$line->item_idx}:{$line->lot_idx}";
            $ws  = DB::table('wo_stock')->where(['work_order_idx' => $wo->work_order_idx, 'item_idx' => $line->item_idx, 'lot_idx' => $line->lot_idx])->lockForUpdate()->first(['qty', 'consumed_qty']);
            $held[$key] ??= ['qty' => (float) ($ws->qty ?? 0), 'consumed' => (float) ($ws->consumed_qty ?? 0)];
            $back  = (float) $line->qty - (float) $line->consumed_qty;
            $shift = min(max(0.0, $back - $held[$key]['qty']), $held[$key]['consumed']);
            if ($shift > self::EPS) {
                StockTxnLine::whereKey($line->stock_txn_line_idx)->update(['consumed_qty' => DB::raw('consumed_qty + ' . $this->str($shift))]);
                $held[$key]['consumed'] -= $shift;
            }
            $held[$key]['qty'] -= $back - $shift;
        }
        app(MaterialIssueService::class)->cancel($wo, $lines->pluck('stock_txn_line_idx')->all());
        foreach ($lines->whereNotNull('repair_link_idx')->groupBy('repair_link_idx') as $linkIdx => $g) {
            RepairLink::whereKey($linkIdx)->update(['issued_qty' => DB::raw('GREATEST(0, issued_qty - ' . $this->str((float) $g->sum('qty')) . ')')]);
        }
    }
}
