<?php

namespace MesCore\Equip\Services;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use MesCore\Config\Models\Item;
use MesCore\Stock\Models\StockLedger;
use MesCore\Stock\Models\StockTxn;
use MesCore\Stock\Models\StockTxnLine;
use MesCore\Stock\Services\StockService;

/**
 * 공구 입고 · 출고 ( 11-30 · 공구 관리 ) — 수량으로만 ( LOT 없음 · lot_idx 0 )
 *   입고 TOOL_IN  ( 구매 외 : 반납 · 기타 ) → 원장 +수량
 *   출고 TOOL_OUT ( 지급 · 폐기 · 기타 )    → 원장 −수량 · 그 창고 재고보다 많이 뺄 수 없다
 *   사유 = stock_txn_line.reason_code · 대상( 설비 · 작업자 ) = tool_txn
 *   구매 입고( IN_PURCHASE )는 입고관리에서 — 여기서는 이력에 같이 보이기만
 *   취소 : 역분개 ( 입고 취소는 그만큼 재고가 남아 있어야 )
 */
class ToolStockService {
    use \MesCore\Support\FormatsQty;

    public const TXN_IN  = 'TOOL_IN';
    public const TXN_OUT = 'TOOL_OUT';
    public const IN_REASONS  = ['RETURN' => '반납', 'ETC' => '기타'];
    public const OUT_REASONS = ['ISSUE' => '지급', 'SCRAP' => '폐기', 'ETC' => '기타'];
    private const PREFIX = [self::TXN_IN => 'TI', self::TXN_OUT => 'TO'];
    private const EPS = 0.000001;

    public function __construct(private StockService $stock) {}

    /**
     * @param array{item_idx:int, warehouse_idx:int, qty:string, reason:string, occurred_at:string, remark:?string, equipment_idx:?int, worker_idx:?int} $d
     * @return array{0: StockTxn, 1: string[]}
     */
    public function write(string $type, array $d): array {
        $occurredAt = Carbon::parse($d['occurred_at']);
        $warnings   = array_filter([$this->stock->checkBackdate($occurredAt)]);
        $item = Item::whereKey($d['item_idx'])->where('item_type', Item::TYPE_TOOL)->first();
        if (!$item) {
            throw ValidationException::withMessages(['item_idx' => ['공구를 고르세요.']]);
        }
        if ($item->is_use !== 'Y' && $type === self::TXN_IN) {
            throw ValidationException::withMessages(['item_idx' => ['미사용 공구입니다. 공구를 사용으로 바꾼 뒤 입고하세요.']]);
        }
        $qty = round((float) $d['qty'], 6);

        $txn = DB::transaction(function () use ($type, $d, $occurredAt, $item, $qty) {
            if ($type === self::TXN_OUT) {
                $have = $this->stock->balanceQty($item->item_idx, 0, (int) $d['warehouse_idx']);
                if ($qty > $have + self::EPS) {
                    throw ValidationException::withMessages(['qty' => ["이 창고의 재고( {$this->num($have)} {$item->spec_unit} )보다 많이 출고할 수 없습니다."]]);
                }
            }
            $txn = StockTxn::create([
                'txn_no'      => $this->stock->nextTxnNo(self::PREFIX[$type], $occurredAt),
                'txn_type'    => $type,
                'occurred_at' => $occurredAt,
                'recorded_at' => now(),
                'status'      => 'DONE',
                'remark'      => $d['remark'] ?? null,
            ]);
            $delta = $type === self::TXN_OUT ? -$qty : $qty;
            $line  = StockTxnLine::create([
                'stock_txn_idx' => $txn->stock_txn_idx,
                'line_no'       => 1,
                'item_idx'      => $item->item_idx,
                'lot_idx'       => 0,
                'warehouse_idx' => (int) $d['warehouse_idx'],
                'qty'           => $this->str($qty),
                'line_status'   => 'DONE',
                'pass_qty'      => $this->str($delta),
                'reason_code'   => $d['reason'],
                'done_at'       => $occurredAt,
                'remark'        => $d['remark'] ?? null,
            ]);
            if (!empty($d['equipment_idx']) || !empty($d['worker_idx'])) {
                DB::table('tool_txn')->insert([
                    'stock_txn_line_idx' => $line->stock_txn_line_idx,
                    'equipment_idx'      => $d['equipment_idx'] ?: null,
                    'worker_idx'         => $d['worker_idx'] ?: null,
                ]);
            }
            $this->stock->post([
                'stock_txn_idx' => $txn->stock_txn_idx, 'stock_txn_line_idx' => $line->stock_txn_line_idx,
                'item_idx' => $item->item_idx, 'lot_idx' => 0, 'warehouse_idx' => (int) $d['warehouse_idx'], 'txn_type' => $type,
            ], $this->str($delta), $occurredAt);

            return $txn;
        });

        return [$txn, array_values($warnings)];
    }

    // 취소 ( 역분개 ) — 공구 입고 · 출고만 ( 구매 입고는 입고관리에서 )
    public function cancel(int $txnIdx): StockTxn {
        return DB::transaction(function () use ($txnIdx) {
            $txn  = StockTxn::whereKey($txnIdx)->lockForUpdate()->first();
            $line = $txn?->lines()->first();
            if (!$txn || !in_array($txn->txn_type, [self::TXN_IN, self::TXN_OUT], true) || $txn->status === 'CANCELED' || !$line) {
                throw ValidationException::withMessages(['txn' => ['취소할 수 있는 공구 입출고가 아닙니다. ( 구매 입고는 입고관리에서 취소 )']]);
            }
            if ($txn->txn_type === self::TXN_IN) {
                $have = $this->stock->balanceQty($line->item_idx, 0, $line->warehouse_idx);
                if ((float) $line->qty > $have + self::EPS) {
                    throw ValidationException::withMessages(['txn' => ["{$txn->txn_no} : 남은 재고( {$this->num($have)} )가 입고 수량보다 적어 취소할 수 없습니다. ( 이미 출고됨 )"]]);
                }
            }

            StockLedger::where('stock_txn_idx', $txn->stock_txn_idx)
                ->whereNull('reverses_idx')->whereNull('reversed_by_idx')->get()
                ->each(fn (StockLedger $l) => $this->stock->reverse($l, now()));

            $line->fill(['line_status' => 'CANCELED'])->save();
            $txn->fill(['status' => 'CANCELED'])->save();
            return $txn;
        });
    }
}
