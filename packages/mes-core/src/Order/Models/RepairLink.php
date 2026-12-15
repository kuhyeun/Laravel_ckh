<?php

namespace MesCore\Order\Models;

use Illuminate\Database\Eloquent\Model;
use MesCore\Stock\Models\StockTxnLine;
use MesCore\Support\RecordsAccount;

// 현물 연결 ( 12-15 · 재설계 2차 ) — 현물 입고 줄 ↔ 현물수정 수주 줄 · 수량
//   입고 줄의 미연결 = 입고 수량 − 연결 합 · 수주 줄의 연결 = 연결 합 ( 상태 미입고 / 일부 / 입고 완료 )
//   생산에 쓸 수 있는 수량 = qty − issued_qty ( 첫 수량 공정 종료 때 자동 출고하며 issued_qty + )
class RepairLink extends Model {
    use \MesCore\Support\SerializesLocalDate;
    use RecordsAccount;

    protected $table      = 'repair_link';
    protected $primaryKey = 'repair_link_idx';

    const CREATED_AT = 'create_datetime';
    const UPDATED_AT = 'update_datetime';

    protected $fillable = ['stock_txn_line_idx', 'sales_order_line_idx', 'qty', 'issued_qty'];

    protected $attributes = [
        'issued_qty' => 0,
    ];

    protected function casts(): array {
        return [
            'qty'        => 'decimal:6',
            'issued_qty' => 'decimal:6',
        ];
    }

    public function receiptLine() {
        return $this->belongsTo(StockTxnLine::class, 'stock_txn_line_idx', 'stock_txn_line_idx');
    }

    public function orderLine() {
        return $this->belongsTo(SalesOrderLine::class, 'sales_order_line_idx', 'sales_order_line_idx');
    }

    // 수주 줄별 연결 · 출고 합 — [ 줄 IDX => ['qty' => 연결, 'issued' => 출고] ] ( 연결이 없는 줄은 빠진다 )
    public static function sumsByOrderLine(array $lineIdxs): array {
        $lineIdxs = array_values(array_unique(array_filter(array_map('intval', $lineIdxs))));
        if (!$lineIdxs) return [];
        return static::query()->whereIn('sales_order_line_idx', $lineIdxs)->groupBy('sales_order_line_idx')
            ->selectRaw('sales_order_line_idx, SUM(qty) as qty, SUM(issued_qty) as issued')->get()
            ->mapWithKeys(fn ($r) => [(int) $r->sales_order_line_idx => ['qty' => round((float) $r->qty, 6), 'issued' => round((float) $r->issued, 6)]])
            ->all();
    }

    // 수주 줄의 연결 상태 — NONE 미입고 / PART 일부 / FULL 입고 완료
    public static function stateOf(float $orderQty, float $linked): string {
        return $linked <= 0.000001 ? 'NONE' : ($linked < $orderQty - 0.000001 ? 'PART' : 'FULL');
    }

    // 아직 생산에 출고되지 않은 연결 수량
    public function openQty(): float {
        return max(0.0, (float) $this->qty - (float) $this->issued_qty);
    }
}
