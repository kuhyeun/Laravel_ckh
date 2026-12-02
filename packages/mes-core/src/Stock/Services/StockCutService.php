<?php

namespace MesCore\Stock\Services;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use MesCore\Config\Models\Item;
use MesCore\Config\Models\Warehouse;
use MesCore\Stock\Models\Lot;
use MesCore\Stock\Models\StockBalance;
use MesCore\Stock\Models\StockLedger;
use MesCore\Stock\Models\StockTxn;
use MesCore\Stock\Models\StockTxnLine;

/**
 * 절단 ( 12-02 · 자재관리 > 절단관리 — 기능 스위치 feature.cutting )
 *   자재 LOT 하나를 잘라 결과 줄( 다른 품목 · 같은 품목 잔재 — 여럿 )마다 새 LOT 으로 · 전표 CUT
 *   줄 1 = 원 LOT ( pass_qty − · book_qty 전 → qty 뒤 ) / 줄 2 … = 결과 LOT ( pass_qty + ) — 재고조정 LOT 전환( StockLotChangeService )과 같은 모양
 *   새 LOT = LotService::issueChangeLot ( 그 품목 규칙 · parent_lot_idx = 원 LOT · source CONVERT — LOT 추적 · 물품표가 그대로 따라온다 )
 *   절단 치수( cut_spec ) : 결과 줄마다 표기용 글자 — 계산에는 쓰지 않는다
 *   결과 품목 : 사용 중 자재 ( 품목관리에 없으면 화면에서 [+ 새 자재 등록] 으로 만든 뒤 고른다 )
 *   취소 : 결과 LOT 에 받은 만큼 남아 있어야 ( 이미 쓴 LOT 이 있으면 막는다 ) — 원장 역분개 · 새 LOT 은 재고 0 으로 남는다
 */
class StockCutService {
    use \MesCore\Support\FormatsQty;

    public const TXN_TYPE  = 'CUT';
    public const NO_PREFIX = 'CT';
    private const EPS = 0.000001;

    public function __construct(private StockService $stock, private LotService $lots) {}

    /**
     * @param array{stock_balance_idx:int, qty:string, occurred_at:string, warehouse_idx:?int, remark:?string,
     *              outputs: array<int, array{item_idx:int, qty:string, cut_spec:?string, remark:?string}>} $data
     * @return array{0: StockTxn, 1: string[]}
     */
    public function cut(array $data): array {
        if (!$this->lots->enabled()) {
            throw ValidationException::withMessages(['stock_balance_idx' => ['LOT 기능이 꺼져 있어 절단을 등록할 수 없습니다. ( 시스템설정 )']]);
        }
        $occurredAt = Carbon::parse($data['occurred_at']);
        $warnings   = array_filter([$this->stock->checkBackdate($occurredAt)]);

        $outputs = array_values($data['outputs'] ?? []);
        if (!$outputs) {
            throw ValidationException::withMessages(['outputs' => ['절단해서 나온 품목을 하나 이상 넣으세요.']]);
        }
        $items  = Item::whereIn('item_idx', array_column($outputs, 'item_idx'))->get()->keyBy('item_idx');
        $errors = [];
        foreach ($outputs as $i => $o) {
            $it = $items->get($o['item_idx'] ?? 0);
            if (!$it || $it->is_use !== 'Y' || $it->item_type !== 'MATERIAL') {
                $errors["outputs.{$i}.item_idx"] = ['사용 중인 자재를 고르세요.'];
            }
            if (round((float) ($o['qty'] ?? 0), 6) <= self::EPS) {
                $errors["outputs.{$i}.qty"] = ['수량을 넣으세요.'];
            }
        }
        if ($errors) throw ValidationException::withMessages($errors);

        $txn = DB::transaction(function () use ($data, $outputs, $items, $occurredAt) {
            $bal = StockBalance::whereKey($data['stock_balance_idx'])->lockForUpdate()->first();
            if (!$bal || !$bal->lot_idx) {
                throw ValidationException::withMessages(['stock_balance_idx' => ['자를 LOT 재고를 찾을 수 없습니다. 새로고침하세요.']]);
            }
            $src  = Lot::find($bal->lot_idx);
            $item = Item::find($bal->item_idx);
            if (!$item || $item->item_type !== 'MATERIAL') {
                throw ValidationException::withMessages(['stock_balance_idx' => ['자재 LOT 만 자를 수 있습니다.']]);
            }
            $book = (float) $bal->qty;
            $qty  = round((float) $data['qty'], 6);
            if ($qty <= self::EPS) {
                throw ValidationException::withMessages(['qty' => ['자를 수량을 넣으세요.']]);
            }
            if ($qty - $book > self::EPS) {
                throw ValidationException::withMessages(['qty' => ["이 LOT 의 재고( {$this->num($book)} )보다 많이 자를 수 없습니다."]]);
            }
            // 결과를 넣을 창고 ( 기본 = 원 LOT 창고 )
            $toWh = (int) ($data['warehouse_idx'] ?? 0) ?: (int) $bal->warehouse_idx;
            if (!Warehouse::whereKey($toWh)->where('is_use', 'Y')->exists()) {
                throw ValidationException::withMessages(['warehouse_idx' => ['결과를 넣을 창고를 고르세요. ( 사용 중 창고 )']]);
            }

            $txn = StockTxn::create([
                'txn_no'      => $this->stock->nextTxnNo(self::NO_PREFIX, $occurredAt),
                'txn_type'    => self::TXN_TYPE,
                'occurred_at' => $occurredAt,
                'recorded_at' => now(),
                'status'      => 'DONE',
                'remark'      => filled($data['remark'] ?? null) ? mb_substr($data['remark'], 0, 2000) : null,
            ]);

            // 줄 1 : 원 LOT ( − )
            $this->line($txn, 1, $item->item_idx, $src->lot_idx, (int) $bal->warehouse_idx, $book, -$qty, null, null, $occurredAt);
            // 줄 2 … : 결과 LOT ( + · 새 LOT )
            foreach ($outputs as $n => $o) {
                $toItem = $items->get($o['item_idx']);
                $toLot  = $this->lots->issueChangeLot($toItem, $src, $occurredAt->format('Y-m-d H:i:s'));
                $toQty  = round((float) $o['qty'], 6);
                $before = $this->stock->balanceQty($toItem->item_idx, $toLot->lot_idx, $toWh);
                $this->line($txn, $n + 2, $toItem->item_idx, $toLot->lot_idx, $toWh, $before, $toQty,
                    filled($o['cut_spec'] ?? null) ? mb_substr(trim($o['cut_spec']), 0, 100) : null,
                    filled($o['remark'] ?? null) ? mb_substr(trim($o['remark']), 0, 200) : null, $occurredAt);
            }
            return $txn;
        });

        return [$txn, array_values($warnings)];
    }

    private function line(StockTxn $txn, int $no, int $itemIdx, int $lotIdx, int $whIdx, float $before, float $delta, ?string $cutSpec, ?string $remark, Carbon $at): void {
        $line = StockTxnLine::create([
            'stock_txn_idx' => $txn->stock_txn_idx,
            'line_no'       => $no,
            'item_idx'      => $itemIdx,
            'lot_idx'       => $lotIdx,
            'warehouse_idx' => $whIdx,
            'qty'           => $this->str($before + $delta),   // 뒤 수량 ( 재고조정 · LOT 전환 줄과 같게 )
            'book_qty'      => $this->str($before),
            'line_status'   => 'DONE',
            'pass_qty'      => $this->str($delta),
            'done_at'       => $at,
            'cut_spec'      => $cutSpec,
            'remark'        => $remark,
        ]);
        $this->stock->post([
            'stock_txn_idx' => $txn->stock_txn_idx, 'stock_txn_line_idx' => $line->stock_txn_line_idx,
            'item_idx' => $itemIdx, 'lot_idx' => $lotIdx, 'warehouse_idx' => $whIdx, 'txn_type' => self::TXN_TYPE,
        ], $this->str($delta), $at);
    }

    public function cancel(int $txnIdx): StockTxn {
        return DB::transaction(function () use ($txnIdx) {
            $txn = StockTxn::whereKey($txnIdx)->lockForUpdate()->first();
            if (!$txn || $txn->txn_type !== self::TXN_TYPE || $txn->status === 'CANCELED') {
                throw ValidationException::withMessages(['txn' => ['취소할 수 있는 절단이 아닙니다.']]);
            }
            // 결과 LOT 에 받은 만큼 남아 있어야 되돌릴 수 있다
            foreach ($txn->lines()->where('pass_qty', '>', 0)->get() as $line) {
                $have = $this->stock->balanceQty($line->item_idx, $line->lot_idx, $line->warehouse_idx);
                if ($have + self::EPS < (float) $line->pass_qty) {
                    $no = Lot::whereKey($line->lot_idx)->value('lot_no');
                    throw ValidationException::withMessages(['txn' => [
                        "결과 LOT( {$no} )을 이미 써서 되돌릴 수 없습니다. ( 받은 {$this->num((float) $line->pass_qty)} · 현재고 {$this->num($have)} )",
                    ]]);
                }
            }
            StockLedger::where('stock_txn_idx', $txn->stock_txn_idx)
                ->whereNull('reverses_idx')->whereNull('reversed_by_idx')->get()
                ->each(fn (StockLedger $l) => $this->stock->reverse($l, now()));
            $txn->lines()->update(['line_status' => 'CANCELED']);
            $txn->fill(['status' => 'CANCELED'])->save();
            return $txn;
        });
    }
}
