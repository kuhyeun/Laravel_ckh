<?php

namespace MesCore\Order\Services;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use MesCore\Config\Models\Item;
use MesCore\Config\Models\Warehouse;
use MesCore\Order\Models\RepairLink;
use MesCore\Order\Models\SalesOrder;
use MesCore\Order\Models\SalesOrderLine;
use MesCore\Production\Models\WorkOrder;
use MesCore\Production\Models\WorkOrderOp;
use MesCore\Production\Services\OpResultService;
use MesCore\Production\Services\WorkOrderSheetService;
use MesCore\Stock\Models\Lot;
use MesCore\Stock\Models\StockBalance;
use MesCore\Stock\Models\StockLedger;
use MesCore\Stock\Models\StockTxn;
use MesCore\Stock\Models\StockTxnLine;
use MesCore\Stock\Services\LotService;
use MesCore\Stock\Services\StockService;

/**
 * 현물 입고 ( 12-09 · 현물수정 재설계 2단계 · 현물수정관리 [현물 입고] 탭 ) — 전표 IN_REPAIR
 *
 *   mode STOCK   : 생산완료품 ( 창고에 있는 제품 A 의 LOT ) → A 를 빼고( − ) 현물품 A-RP 를 넣는다( + ) · 두 줄
 *                  현물 LOT 의 parent_lot_idx = 원래 A LOT ( LOT 추적이 이어진다 )
 *        SHIPPED : 출하품 ( 고객에게서 돌아온 물건 ) → 현물품 A-RP 만 넣는다( + ) · 한 줄 · 원래 출하와 잇지 않는다 ( 「출하된 품목 보기」는 참고만 )
 *        WIP     : 공정 중 ( 5단계 ) — 진행 중 작업지시의 남은 수량 중 일부 · 전부를 현물품으로 넣는다( + ) · 한 줄 · 이미 입고된 제품은 A 그대로
 *                  수량 ≤ 만들 수량( 지시 − 이미 전환 ) − 제품 입고 · 작업 중 세션이 있으면 막음 · 지시 = 전표 repair_work_order_idx
 *                  12-14 : 전환한 수량만 지시에서 뺀다( work_order.repair_qty + ) — 남은 수량이 있으면 지시는 그대로 진행
 *                          남은 수량을 다 넘길 때만 지시 완료 · 남은 공정은 완료로 ( 미달 사유 「현물 전환 전표번호」 — 취소할 때 이 표시로 되돌린다 )
 *                          수주에서 만든 지시면 그 수주 줄에도 전환 수량( sales_order_line.repair_qty + · 출처 줄 work_order_source.repair_qty + )
 *                          → 남은 출하에서 빠진다 · 다 끝났으면 줄 · 수주 완료 ( 다시 만든 현물은 현물수정 수주로 출하 )
 *                  현물 LOT 의 부모 = 지시 LOT( 지시 방식 ) · 마지막 실적 LOT( 실적 방식 ) · 없으면 없음
 *   현물품 = RepairItemService::itemFor ( 처음이면 품번-RP 로 자동 생성 ) · 새 LOT 출처 REPAIR ( LOT 기능이 꺼져 있으면 LOT 없이 )
 *   전표 remark = 구분( MODES ) · 줄 remark = 사유( 넣었을 때만 ) · 고객사( partner_idx ) 는 출하품에만 ( 고르면 )
 *   취소 : 모든 줄 역분개 — 받은 현물 LOT · 창고에 받은 만큼 남아 있어야 ( 현물 LOT 은 재고 0 으로 남는다 ) · 공정 중 전환이면 지시를 다시 연다
 *   「현물수정 사용」( feature.repair ) 이 꺼져 있으면 막는다
 *
 *   2차 ( 12-15 · docs/현물수정-재설계-2차.md ) — 현물수정 수주가 먼저 · 현물은 나중에 들어와 수주 줄에 연결 ( repair_link )
 *     현물 입고 탭에서는 STOCK · SHIPPED 만 ( TAB_MODES ) — 공정 중은 공정실적 [현물 전환]으로만
 *     WIP ( 4단계 ) : 공정별로 전환 — ops = [ { work_order_op_idx, qty } ] · 공정마다 + 줄 하나 ( 현물 LOT 부모 = 그 공정의 마지막 실적 LOT · 지시 LOT 방식이면 지시 LOT )
 *       공정마다 수량 ≤ 전환 가능( OpResultService::repairOps — 실적 − 다음 공정 투입 − 이미 전환 ) · 합계 ≤ 남은 수량( 만들 수량 − 제품 입고 )
 *       work_order_op.repair_qty + · 재공 이력 REPAIR( 그 공정 − · repair_line_idx ) · 지시 repair_qty + 합계 · 수주 줄 전환 수량( 12-14 ) · 미연결 입고
 *       합계 = 남은 수량이면 남은 공정 완료 표시 · 지시 완료 / 취소하면 공정별로 되돌리고 지시를 다시 연다
 *     입고할 때 수주 줄을 고르면 바로 연결 ( 수량 = min( 입고 수량 , 수주 줄 남은 수량 ) )
 *     link   : 입고 줄( + 줄 ) ↔ 열린 현물수정 수주 줄 · 품목 = 그 현물품의 원래 품목 · 수량 ≤ min( 입고 줄 미연결 , 수주 줄 남은 )
 *              같은 두 줄을 다시 연결하면 그 행의 수량 + · 고객사가 다르면 경고만
 *     unlink : 그 연결분이 생산에 출고됐으면( issued_qty > 0 ) 막는다 · 그 수주 지시의 현물 공정이 작업 중이어도 막는다 ( 12-16 · cancel 도 같음 )
 *     cancel : 연결도 같이 해제한다 ( 12-16 ) — 하나라도 생산에 출고됐으면( issued_qty > 0 ) 막는다
 */
class RepairStockService {
    use \MesCore\Support\FormatsQty;

    public const TXN_TYPE  = 'IN_REPAIR';
    public const NO_PREFIX = 'RI';
    public const MODES     = ['STOCK' => '재고 전환', 'SHIPPED' => '출하품 입고', 'WIP' => '공정 중 전환'];
    public const TAB_MODES = ['STOCK', 'SHIPPED'];   // 현물 입고 탭에서 고르는 것 ( 12-15 — 공정 중은 공정실적에서만 )
    public const WIP_MARK  = '현물 전환';   // 멈출 때 남은 공정의 미달 사유 앞말

    private const EPS = 0.000001;

    public function __construct(private StockService $stock, private LotService $lots, private RepairItemService $items) {}

    /**
     * @param array{mode:string, stock_balance_idx:?int, item_idx:?int, partner_idx:?int, qty:string, warehouse_idx:?int, occurred_at:string, remark:?string} $data
     * @return array{0: StockTxn, 1: string[]}
     */
    public function receive(array $data): array {
        $this->items->assertEnabled();
        $mode = $data['mode'] ?? '';
        if (!isset(self::MODES[$mode])) {
            throw ValidationException::withMessages(['mode' => ['구분( 재고 전환 · 출하품 입고 · 공정 중 전환 )을 고르세요.']]);
        }
        $occurredAt = Carbon::parse($data['occurred_at']);
        $warnings   = array_filter([$this->stock->checkBackdate($occurredAt)]);

        $txn = DB::transaction(function () use ($mode, $data, $occurredAt, &$warnings) {
            $txn = match ($mode) {
                'STOCK'   => $this->fromStock($data, $occurredAt),
                'SHIPPED' => $this->fromShipped($data, $occurredAt),
                'WIP'     => $this->fromWip($data, $occurredAt),
            };
            // 입고하면서 현물수정 수주 줄에 바로 연결 ( 선택 · 12-15 ) — 수량 = min( 입고 , 수주 줄 남은 )
            $orderLineIdx = (int) ($data['sales_order_line_idx'] ?? 0);
            if ($orderLineIdx && $mode !== 'WIP') {
                $line = $this->receiptLine((int) $txn->lines()->where('pass_qty', '>', 0)->value('stock_txn_line_idx'));
                $left = $this->orderLeft($this->openOrderLine($orderLineIdx, 'sales_order_line_idx'));
                if ($left <= self::EPS) {
                    throw ValidationException::withMessages(['sales_order_line_idx' => ['고른 수주 줄은 이미 현물이 다 연결되었습니다. 다시 고르세요.']]);
                }
                array_push($warnings, ...$this->linkLine($line, $orderLineIdx, min((float) $line->pass_qty, $left)));
            }
            return $txn;
        });

        return [$txn, array_values($warnings)];
    }

    // 생산완료품 — A LOT 재고 − / 현물 LOT +
    private function fromStock(array $data, Carbon $at): StockTxn {
        $bal = StockBalance::whereKey((int) ($data['stock_balance_idx'] ?? 0))->lockForUpdate()->first();
        if (!$bal || (float) $bal->qty <= self::EPS) {
            throw ValidationException::withMessages(['stock_balance_idx' => ['바꿀 재고를 고르세요. ( 재고가 없으면 새로고침하세요 )']]);
        }
        $item = $this->baseItem((int) $bal->item_idx, 'stock_balance_idx');
        $book = (float) $bal->qty;
        $qty  = $this->qty($data);
        if ($qty - $book > self::EPS) {
            throw ValidationException::withMessages(['qty' => ["재고( {$this->num($book)} )보다 많이 바꿀 수 없습니다."]]);
        }
        $toWh = $this->warehouse((int) ($data['warehouse_idx'] ?? 0) ?: (int) $bal->warehouse_idx);

        $src    = $bal->lot_idx ? Lot::find($bal->lot_idx) : null;
        $repair = $this->items->itemFor($item);
        $toLot  = $this->newLot($repair, $src, $at, $item->item_code);
        $toBook = $this->stock->balanceQty($repair->item_idx, (int) $toLot?->lot_idx, $toWh);
        $note   = ($data['remark'] ?? null) ?: null;

        $txn = $this->header('STOCK', $at, null);
        $this->line($txn, 1, $item->item_idx, (int) $bal->lot_idx, (int) $bal->warehouse_idx, $book, -$qty, $note, $at);
        $this->line($txn, 2, $repair->item_idx, (int) $toLot?->lot_idx, $toWh, $toBook, $qty, $note, $at);
        return $txn;
    }

    // 출하품 — 현물 LOT + 만
    private function fromShipped(array $data, Carbon $at): StockTxn {
        $item   = $this->baseItem((int) ($data['item_idx'] ?? 0), 'item_idx');
        $qty    = $this->qty($data);
        if (!(int) ($data['warehouse_idx'] ?? 0)) {
            throw ValidationException::withMessages(['warehouse_idx' => ['받을 창고를 고르세요.']]);
        }
        $toWh   = $this->warehouse((int) $data['warehouse_idx']);
        $partner = (int) ($data['partner_idx'] ?? 0) ?: null;
        if ($partner && !DB::table('partner')->where('partner_idx', $partner)->exists()) {
            throw ValidationException::withMessages(['partner_idx' => ['고객사를 찾을 수 없습니다.']]);
        }

        $repair = $this->items->itemFor($item);
        $toLot  = $this->newLot($repair, null, $at, $item->item_code);
        $toBook = $this->stock->balanceQty($repair->item_idx, (int) $toLot?->lot_idx, $toWh);

        $txn = $this->header('SHIPPED', $at, $partner);
        $this->line($txn, 1, $repair->item_idx, (int) $toLot?->lot_idx, $toWh, $toBook, $qty, ($data['remark'] ?? null) ?: null, $at);
        return $txn;
    }

    // 공정 중 — 공정별 전환 ( 12-15 · 2차 4단계 ) : 공정마다 현물 LOT + 한 줄 · 공정 전환 수량 · 재공 이력
    private function fromWip(array $data, Carbon $at): StockTxn {
        $wo = WorkOrder::whereKey((int) ($data['work_order_idx'] ?? 0))->lockForUpdate()->first();
        if (!$wo || $wo->status !== 'RUN') {
            throw ValidationException::withMessages(['work_order_idx' => ['진행 중인 작업지시를 고르세요. ( 새로고침하세요 )']]);
        }
        $item = $this->baseItem((int) $wo->item_idx, 'work_order_idx');
        $ops  = WorkOrderOp::with('process')->where('work_order_idx', $wo->work_order_idx)->orderBy('seq')->lockForUpdate()->get();
        if (DB::table('work_order_op_session')->whereIn('work_order_op_idx', $ops->pluck('work_order_op_idx'))->whereNull('ended_at')->exists()) {
            throw ValidationException::withMessages(['work_order_idx' => ["{$wo->wo_no} 에 작업 중인 공정이 있습니다. 작업을 먼저 끝내세요."]]);
        }

        // 공정별 수량 — 전환 가능 안에서
        $results = app(OpResultService::class);
        $can     = collect($results->repairOps($wo, $ops))->keyBy('work_order_op_idx');
        $want    = [];
        foreach (array_values($data['ops'] ?? []) as $i => $row) {
            $q = round((float) ($row['qty'] ?? 0), 6);
            if ($q <= self::EPS) {
                continue;
            }
            $opIdx = (int) ($row['work_order_op_idx'] ?? 0);
            $c     = $can->get($opIdx);
            if (!$c) {
                throw ValidationException::withMessages(["ops.{$i}.qty" => ['현물로 전환할 수 없는 공정입니다. ( 마지막 공정 · 검사 · 원자재출고 공정은 안 됨 ) 새로고침하세요.']]);
            }
            if ($q - $c['available'] > self::EPS) {
                throw ValidationException::withMessages(["ops.{$i}.qty" => ["{$c['op_name']} : 전환할 수 있는 수량은 {$this->num($c['available'])} 입니다. ( 실적 {$this->num($c['qty'])} − 다음 공정 투입 {$this->num($c['used'])} − 이미 전환 {$this->num($c['repair_qty'])} )"]]);
            }
            $want[$opIdx] = ($want[$opIdx] ?? 0) + $q;
        }
        if (!$want) {
            throw ValidationException::withMessages(['ops' => ['전환할 수량을 공정에 넣으세요.']]);
        }
        $total = array_sum($want);
        $left  = $wo->planQty() - $results->receivedQty($wo);   // 남은 수량 = 지시 − 이미 전환 − 제품 입고
        if ($total - $left > self::EPS) {
            throw ValidationException::withMessages(['ops' => ["전환 합계( {$this->num($total)} )가 남은 수량( {$this->num(max(0, $left))} )보다 많습니다."]]);
        }
        if (!(int) ($data['warehouse_idx'] ?? 0)) {
            throw ValidationException::withMessages(['warehouse_idx' => ['받을 창고를 고르세요.']]);
        }
        $toWh   = $this->warehouse((int) $data['warehouse_idx']);
        $repair = $this->items->itemFor($item);
        $note   = ($data['remark'] ?? null) ?: null;
        $wip    = app(\MesCore\Production\Services\WipService::class);

        $txn = $this->header('WIP', $at, null, (int) $wo->work_order_idx);
        $no  = 0;
        foreach ($ops->whereIn('work_order_op_idx', array_keys($want)) as $op) {
            $q      = $want[$op->work_order_op_idx];
            $toLot  = $this->newLot($repair, $this->opLot($wo, $op), $at, $item->item_code);
            $toBook = $this->stock->balanceQty($repair->item_idx, (int) $toLot?->lot_idx, $toWh);
            $line   = $this->line($txn, ++$no, $repair->item_idx, (int) $toLot?->lot_idx, $toWh, $toBook, $q, $note, $at);
            $op->repair_qty = $this->str((float) $op->repair_qty + $q);
            $op->save();
            $wip->recordRepair($wo, $op, (int) $line->stock_txn_line_idx, $q, $at);
        }

        // 지시 · 수주 줄 ( 12-14 ) — 만들 수량에서 뺀다
        $wo->repair_qty = $this->str((float) $wo->repair_qty + $total);
        $this->bumpOrderRepair($wo, $total);

        // 남은 수량을 다 넘겼으면 지시 멈춤 : 남은 공정 완료( 표시 ) · 지시 완료 — 아니면 그대로 진행
        if ($left - $total <= self::EPS) {
            foreach ($ops->where('status', '!=', 'DONE') as $op) {
                $op->fill(['status' => 'DONE', 'done_at' => $at, 'short_reason' => self::WIP_MARK . " {$txn->txn_no}"])->save();
            }
            $wo->status = 'DONE';
        }
        $wo->save();
        app(WorkOrderSheetService::class)->refreshStatus($wo->sheet);
        return $txn;
    }

    // 지시의 현물 전환 수량을 그 지시가 담은 수주 줄에 ± ( 12-14 )
    //   + : 나중에 담은 출처 줄부터 ( 그 줄에서 아직 안 만든 몫 = 담은 − 생산 − 이미 전환 까지 )
    //   − ( 취소 ) : 전환이 붙어 있는 출처 줄에서 나중 것부터 되돌린다
    //   줄 상태 · 수주 상태를 다시 맞춘다 ( 출하 + 전환 ≥ 수량 → 줄 완료 · 모든 줄 완료 → 수주 완료 )
    private function bumpOrderRepair(WorkOrder $wo, float $qty): void {
        $sources = \MesCore\Production\Models\WorkOrderSource::where('work_order_idx', $wo->work_order_idx)
            ->orderByDesc('work_order_source_idx')->lockForUpdate()->get();
        $left    = abs($qty);
        $orders  = [];
        foreach ($sources as $src) {
            if ($left <= self::EPS) {
                break;
            }
            $take = $qty > 0
                ? min($left, max(0.0, (float) $src->qty - (float) $src->produced_qty - (float) $src->repair_qty))
                : min($left, (float) $src->repair_qty);
            if ($take <= self::EPS) {
                continue;
            }
            $sign = $qty > 0 ? 1 : -1;
            DB::table('work_order_source')->where('work_order_source_idx', $src->work_order_source_idx)
                ->update(['repair_qty' => $this->str(max(0.0, (float) $src->repair_qty + $sign * $take))]);
            $line = \MesCore\Order\Models\SalesOrderLine::whereKey($src->sales_order_line_idx)->lockForUpdate()->first();
            if ($line) {
                $line->repair_qty = $this->str(max(0.0, (float) $line->repair_qty + $sign * $take));
                $line->refreshShipStatus();
                $line->save();
                $orders[(int) $line->sales_order_idx] = true;
            }
            $left -= $take;
        }
        foreach (array_keys($orders) as $oi) {
            app(\MesCore\Shipment\Services\ShipmentService::class)->refreshOrderStatus($oi);
        }
    }

    // 공정 중 전환의 원래 LOT — 지시 LOT( 지시 방식 ) · 그 공정의 마지막 실적 LOT( 실적 방식 · 12-15 )
    private function opLot(WorkOrder $wo, WorkOrderOp $op): ?Lot {
        $idx = $wo->isRunLot() ? null : $wo->lot_idx;
        $idx ??= DB::table('work_order_op_run')->where('work_order_op_idx', $op->work_order_op_idx)->where('is_canceled', 'N')->whereNotNull('lot_idx')
            ->orderByDesc('run_idx')->value('lot_idx');
        return $idx ? Lot::find($idx) : null;
    }

    // 공정 중 전환 취소 — 공정별 전환 수량 · 재공 이력( 12-15 ) · 지시 · 수주 줄( 12-14 )을 되돌리고 · 그 전환이 지시를 멈췄으면 다시 연다
    //   ( 그 전환이 완료로 바꾼 공정만 · 시작했으면 진행 · 아니면 대기 )
    private function reopenWip(StockTxn $txn): void {
        $wo = WorkOrder::whereKey($txn->repair_work_order_idx)->lockForUpdate()->first();
        if (!$wo) {
            return;
        }
        $lineIdxs = $txn->lines()->where('pass_qty', '>', 0)->pluck('stock_txn_line_idx')->all();
        foreach (app(\MesCore\Production\Services\WipService::class)->reverseRepair($lineIdxs)->groupBy('work_order_op_idx') as $opIdx => $rows) {
            $op = WorkOrderOp::whereKey($opIdx)->lockForUpdate()->first();
            if ($op) {
                $op->repair_qty = $this->str(max(0.0, (float) $op->repair_qty + (float) $rows->sum('qty')));   // 줄 수량은 − 라 더하면 준다
                $op->save();
            }
        }
        $qty = (float) $txn->lines()->where('pass_qty', '>', 0)->sum('pass_qty');
        if ($qty > self::EPS) {
            $wo->repair_qty = $this->str(max(0.0, (float) $wo->repair_qty - $qty));
            $wo->save();
            $this->bumpOrderRepair($wo, -$qty);
        }
        if ($wo->status !== 'DONE') {
            return;
        }
        $ops = WorkOrderOp::where('work_order_idx', $wo->work_order_idx)->orderBy('seq')->lockForUpdate()->get();
        if (!$ops->contains(fn (WorkOrderOp $o) => $o->short_reason === self::WIP_MARK . " {$txn->txn_no}")) {
            return;   // 이 전환이 멈춘 지시가 아니다 ( 그 뒤 정상으로 끝난 지시 )
        }
        foreach ($ops->where('short_reason', self::WIP_MARK . " {$txn->txn_no}") as $op) {
            $started = (float) $op->qty > self::EPS || $op->started_at;
            $op->fill(['status' => $started ? 'RUN' : 'WAIT', 'done_at' => null, 'short_reason' => null])->save();
        }
        $wo->status = $ops->contains(fn (WorkOrderOp $o) => $o->status !== 'WAIT') ? 'RUN' : 'WAIT';
        $wo->save();
        app(WorkOrderSheetService::class)->refreshStatus($wo->sheet);
    }

    public function cancel(int $txnIdx): StockTxn {
        return DB::transaction(function () use ($txnIdx) {
            $txn = StockTxn::whereKey($txnIdx)->lockForUpdate()->first();
            if (!$txn || $txn->txn_type !== self::TXN_TYPE || $txn->status === 'CANCELED') {
                throw ValidationException::withMessages(['txn' => ['취소할 수 있는 현물 입고가 아닙니다. 새로고침하세요.']]);
            }
            // 수주 줄 연결은 같이 해제한다 ( 12-16 · 전에는 먼저 해제해야 했다 ) — 작업 중이거나 생산에 출고된 연결이 있으면 막는다
            //   출고 수량도 본다 : LOT 을 안 쓰면 같은 품목 현물 재고가 합쳐져 아래 재고 확인만으로는 이미 쓴 입고를 못 거른다
            $links = fn () => RepairLink::whereIn('stock_txn_line_idx', $txn->lines()->pluck('stock_txn_line_idx'));
            $this->assertNotWorking($links()->pluck('sales_order_line_idx')->all(), 'txn');
            $linked = $links()->with('orderLine.order:sales_order_idx,order_no')->lockForUpdate()->get();
            $issued = $linked->filter(fn (RepairLink $l) => (float) $l->issued_qty > self::EPS);
            if ($issued->isNotEmpty()) {
                $nos = $issued->map(fn (RepairLink $l) => $l->orderLine?->order?->order_no)->filter()->unique()->implode(', ');
                throw ValidationException::withMessages(['txn' => ["{$txn->txn_no} : 연결된 현물수정 수주( {$nos} )의 생산에 {$this->num((float) $issued->sum('issued_qty'))} 이 이미 출고되어 취소할 수 없습니다."]]);
            }
            // 받은 쪽( + 줄 )에 그만큼 남아 있어야 되돌릴 수 있다 ( 작업지시 자재로 나갔거나 옮겼으면 막힘 )
            foreach ($txn->lines()->where('pass_qty', '>', 0)->get() as $line) {
                $have = $this->stock->balanceQty($line->item_idx, $line->lot_idx, $line->warehouse_idx);
                if ($have + self::EPS < (float) $line->pass_qty) {
                    $no = $line->lot_idx ? Lot::whereKey($line->lot_idx)->value('lot_no') : Item::whereKey($line->item_idx)->value('item_code');
                    throw ValidationException::withMessages(['txn' => [
                        "{$txn->txn_no} : 받은 현물( {$no} )의 재고가 줄어 취소할 수 없습니다. ( 받은 {$this->num((float) $line->pass_qty)} · 현재고 {$this->num($have)} )",
                    ]]);
                }
            }
            $linked->each->delete();
            StockLedger::where('stock_txn_idx', $txn->stock_txn_idx)
                ->whereNull('reverses_idx')->whereNull('reversed_by_idx')->get()
                ->each(fn (StockLedger $l) => $this->stock->reverse($l, now()));
            $txn->lines()->update(['line_status' => 'CANCELED']);
            $txn->fill(['status' => 'CANCELED'])->save();
            if ($txn->repair_work_order_idx) {
                $this->reopenWip($txn);
            }
            return $txn;
        });
    }

    // ---- 현물수정 수주 연결 ( 12-15 · 2차 ) ----

    /** @return string[] 경고 ( 고객사 다름 ) */
    public function link(int $receiptLineIdx, int $orderLineIdx, float $qty): array {
        $this->items->assertEnabled();
        return DB::transaction(function () use ($receiptLineIdx, $orderLineIdx, $qty) {
            $line = $this->receiptLine($receiptLineIdx);
            return $this->linkLine($line, $orderLineIdx, round($qty, 6));
        });
    }

    public function unlink(int $linkIdx): RepairLink {
        $this->items->assertEnabled();
        return DB::transaction(function () use ($linkIdx) {
            $this->assertNotWorking(RepairLink::whereKey($linkIdx)->pluck('sales_order_line_idx')->all(), 'repair_link_idx');   // 12-16
            $link = RepairLink::whereKey($linkIdx)->lockForUpdate()->first();
            if (!$link) {
                throw ValidationException::withMessages(['repair_link_idx' => ['연결을 찾을 수 없습니다. 새로고침하세요.']]);
            }
            if ((float) $link->issued_qty > self::EPS) {
                throw ValidationException::withMessages(['repair_link_idx' => ["이 연결분 중 {$this->num((float) $link->issued_qty)} 이 이미 생산에 출고되어 해제할 수 없습니다."]]);
            }
            $link->delete();
            return $link;
        });
    }

    private function assertNotWorking(array $orderLineIdxs, string $field): void {
        app(\MesCore\Production\Services\RepairIssueService::class)->assertNotWorking($orderLineIdxs, $field);
    }

    // 입고 줄의 미연결 수량 = 입고 − 연결 합
    public function unlinkedQty(StockTxnLine $line): float {
        return max(0.0, (float) $line->pass_qty - (float) RepairLink::where('stock_txn_line_idx', $line->stock_txn_line_idx)->sum('qty'));
    }

    // 수주 줄의 남은( 아직 현물이 연결되지 않은 ) 수량 = 수량 − 연결 합
    public function orderLeft(SalesOrderLine $line): float {
        return max(0.0, (float) $line->qty - (float) RepairLink::where('sales_order_line_idx', $line->sales_order_line_idx)->sum('qty'));
    }

    // 연결 — 품목 · 수량 확인 · 같은 두 줄이면 수량 + ( 트랜잭션 안 · 입고 줄은 잠근 것 )
    private function linkLine(StockTxnLine $line, int $orderLineIdx, float $qty): array {
        $order = $this->openOrderLine($orderLineIdx, 'sales_order_line_idx');
        $base  = (int) Item::whereKey($line->item_idx)->value('base_item_idx');
        if ($base !== (int) $order->item_idx) {
            $want = Item::whereKey($order->item_idx)->value('item_code');
            throw ValidationException::withMessages(['sales_order_line_idx' => ["품목이 다릅니다. ( 수주 품목 {$want} 의 현물품만 연결할 수 있습니다 )"]]);
        }
        if ($qty <= self::EPS) {
            throw ValidationException::withMessages(['qty' => ['연결할 수량을 넣으세요.']]);
        }
        $free = $this->unlinkedQty($line);
        $left = $this->orderLeft($order);
        if ($qty - min($free, $left) > self::EPS) {
            throw ValidationException::withMessages(['qty' => ["입고 줄의 미연결 {$this->num($free)} · 수주 줄의 남은 {$this->num($left)} 중 작은 수량까지 연결할 수 있습니다."]]);
        }

        $link = RepairLink::where('stock_txn_line_idx', $line->stock_txn_line_idx)->where('sales_order_line_idx', $order->sales_order_line_idx)->lockForUpdate()->first();
        if ($link) {
            $link->qty = $this->str((float) $link->qty + $qty);
            $link->save();
        } else {
            RepairLink::create(['stock_txn_line_idx' => $line->stock_txn_line_idx, 'sales_order_line_idx' => $order->sales_order_line_idx, 'qty' => $this->str($qty)]);
        }

        // 고객사가 다르면 경고만 ( 출하품 입고에 고객사를 넣었을 때 )
        $txnPartner   = (int) StockTxn::whereKey($line->stock_txn_idx)->value('partner_idx');
        $orderPartner = (int) $order->order->partner_idx;
        if ($txnPartner && $orderPartner && $txnPartner !== $orderPartner) {
            $names = DB::table('partner')->whereIn('partner_idx', [$txnPartner, $orderPartner])->pluck('partner_name', 'partner_idx');
            return ["입고 고객사( {$names[$txnPartner]} )와 수주 고객사( {$names[$orderPartner]} )가 다릅니다."];
        }
        return [];
    }

    // 연결할 수 있는 입고 줄 — 완료된 현물 입고 전표의 + 줄 ( 잠근다 )
    private function receiptLine(int $lineIdx): StockTxnLine {
        $line = StockTxnLine::whereKey($lineIdx)->lockForUpdate()->first();
        $txn  = $line ? StockTxn::find($line->stock_txn_idx) : null;
        if (!$line || !$txn || $txn->txn_type !== self::TXN_TYPE || $txn->status !== 'DONE' || $line->line_status !== 'DONE' || (float) $line->pass_qty <= self::EPS) {
            throw ValidationException::withMessages(['stock_txn_line_idx' => ['연결할 수 있는 현물 입고가 아닙니다. 새로고침하세요.']]);
        }
        return $line;
    }

    // 열린 현물수정 수주 줄 — 수주 미확정 · 확정 · 줄 진행 ( 잠근다 )
    private function openOrderLine(int $lineIdx, string $field): SalesOrderLine {
        $line = SalesOrderLine::whereKey($lineIdx)->with('order')->lockForUpdate()->first();
        if (!$line || !$line->order || $line->order->order_type !== SalesOrder::TYPE_REPAIR
            || !in_array($line->order->status, SalesOrder::EDITABLE_STATUSES, true) || $line->line_status !== 'OPEN') {
            throw ValidationException::withMessages([$field => ['열려 있는 현물수정 수주 줄을 고르세요. ( 새로고침하세요 )']]);
        }
        return $line;
    }

    // 원래 품목 — 사용 중 제품 ( 현물품 · 세트 · 공구 · 자재는 안 됨 )
    private function baseItem(int $itemIdx, string $field): Item {
        $item = Item::find($itemIdx);
        if (!$item || $item->is_use !== 'Y') {
            throw ValidationException::withMessages([$field => ['품목을 고르세요. ( 사용 중 품목 )']]);
        }
        if ($item->item_type !== 'PRODUCT') {
            throw ValidationException::withMessages([$field => ["{$item->item_code} 은 제품이 아니라 현물로 바꿀 수 없습니다."]]);
        }
        if ($item->item_kind === Item::KIND_REPAIR) {
            throw ValidationException::withMessages([$field => ["{$item->item_code} 은 이미 현물품입니다."]]);
        }
        return $item;
    }

    private function qty(array $data): float {
        $qty = round((float) ($data['qty'] ?? 0), 6);
        if ($qty <= self::EPS) {
            throw ValidationException::withMessages(['qty' => ['수량을 넣으세요.']]);
        }
        return $qty;
    }

    private function warehouse(int $whIdx): int {
        if (!Warehouse::whereKey($whIdx)->where('is_use', 'Y')->exists()) {
            throw ValidationException::withMessages(['warehouse_idx' => ['받을 창고를 고르세요. ( 사용 중 창고 )']]);
        }
        return $whIdx;
    }

    // 현물 LOT — LOT 기능이 꺼져 있으면 없음( lot_idx 0 )
    private function newLot(Item $repair, ?Lot $src, Carbon $at, string $baseCode): ?Lot {
        if (!$this->lots->enabled()) {
            return null;
        }
        return $this->lots->issueChangeLot($repair, $src, $at->format('Y-m-d H:i:s'), null, 'REPAIR', $repair->item_code ?: $baseCode);
    }

    private function header(string $mode, Carbon $at, ?int $partnerIdx, ?int $woIdx = null): StockTxn {
        return StockTxn::create([
            'txn_no'      => $this->stock->nextTxnNo(self::NO_PREFIX, $at),
            'txn_type'    => self::TXN_TYPE,
            'occurred_at' => $at,
            'recorded_at' => now(),
            'partner_idx' => $partnerIdx,
            'repair_work_order_idx' => $woIdx,   // 공정 중 전환
            'status'      => 'DONE',
            'remark'      => self::MODES[$mode],   // 구분 ( 이력 「구분」 )
        ]);
    }

    private function line(StockTxn $txn, int $no, int $itemIdx, int $lotIdx, int $whIdx, float $before, float $delta, ?string $note, Carbon $at): StockTxnLine {
        $line = StockTxnLine::create([
            'stock_txn_idx' => $txn->stock_txn_idx,
            'line_no'       => $no,
            'item_idx'      => $itemIdx,
            'lot_idx'       => $lotIdx,
            'warehouse_idx' => $whIdx,
            'qty'           => $this->str($before + $delta),   // 뒤 수량 ( LOT 전환 줄과 같게 )
            'book_qty'      => $this->str($before),
            'line_status'   => 'DONE',
            'pass_qty'      => $this->str($delta),
            'done_at'       => $at,
            'remark'        => $note !== null ? mb_substr($note, 0, 200) : null,
        ]);
        $this->stock->post([
            'stock_txn_idx' => $txn->stock_txn_idx, 'stock_txn_line_idx' => $line->stock_txn_line_idx,
            'item_idx' => $itemIdx, 'lot_idx' => $lotIdx, 'warehouse_idx' => $whIdx, 'txn_type' => self::TXN_TYPE,
        ], $this->str($delta), $at);
        return $line;
    }
}
