<?php

namespace MesCore\Order\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use MesCore\Config\Models\Item;
use MesCore\Production\Models\WorkOrderSource;

// 수주 줄 ( SAL-02 ) — 품목별 납품일 · 단가는 줄에 저장 ( 품목 단가를 나중에 바꿔도 그대로 )
class SalesOrderLine extends Model {
    use \MesCore\Support\SerializesLocalDate;   // 날짜 JSON = KST ( 12-02 · 기본은 UTC 로 바꿔 9 시간 어긋나 보였다 )

    protected $table      = 'sales_order_line';
    protected $primaryKey = 'sales_order_line_idx';
    public $incrementing  = true;

    const CREATED_AT = 'create_datetime';
    const UPDATED_AT = 'update_datetime';

    const LINE_STATUSES = [
        'OPEN'     => '진행',
        'DONE'     => '출하 완료',
        'CANCELED' => '취소',
    ];

    protected $fillable = [
        'sales_order_idx',
        'line_no',
        'item_idx',
        'drawing_version_idx',   // 도면 버전 ( 12-01 · 수주 당시 )
        'qty',
        'unit_price',
        'amount',
        'due_date',
        'line_status',
        'remark',
        'create_account_idx',
        'update_account_idx',
    ];

    protected $attributes = [
        'line_status'  => 'OPEN',
        'produced_qty' => 0,
        'shipped_qty'  => 0,
        'repair_qty'   => 0,
    ];

    protected function casts(): array {
        return [
            'due_date'     => 'date:Y-m-d',
            'qty'          => 'decimal:6',
            'unit_price'   => 'decimal:2',
            'amount'       => 'decimal:2',
            'produced_qty' => 'decimal:6',
            'shipped_qty'  => 'decimal:6',
            'repair_qty'   => 'decimal:6',   // 공정 중 현물 전환 수량 ( 12-14 · 남은 출하에서 뺀다 )
        ];
    }

    protected static function booted(): void {
        static::creating(function (self $m) {
            if (empty($m->create_account_idx)) {
                $m->create_account_idx = Auth::id() ?? 0;
            }
        });
        static::updating(function (self $m) {
            $m->update_account_idx = Auth::id();
        });
    }

    public function order() {
        return $this->belongsTo(SalesOrder::class, 'sales_order_idx', 'sales_order_idx');
    }

    public function item() {
        return $this->belongsTo(Item::class, 'item_idx', 'item_idx');
    }

    // 아래 단계가 붙었는가 — 생산 · 출하 수량이 있거나 이 줄을 담은 작업지시( 취소 제외 ) · 출하대기가 있으면
    //   붙은 줄은 품목 변경 · 삭제 불가, 수량은 생산량 · ( 출하량 + 출하대기 ) 아래로 못 줄임 ( 30-수주 §6 · 50-생산 §4 · 60-출하 )
    public function hasDownstream(): bool {
        return (float) $this->produced_qty > 0 || (float) $this->shipped_qty > 0 || (float) $this->repair_qty > 0 || $this->directedQty() > 0 || $this->pendingShipQty() > 0;
    }

    // 이 줄을 담은 출하대기( 아직 안 나간 출하 )의 수량 합
    public function pendingShipQty(): float {
        if (!$this->sales_order_line_idx) {
            return 0;
        }
        return (float) \MesCore\Shipment\Models\ShipmentLine::where('sales_order_line_idx', $this->sales_order_line_idx)
            ->whereHas('shipment', fn ($q) => $q->where('status', 'WAIT'))
            ->sum('qty');
    }

    // 이 줄을 담은 작업지시( 취소 제외 )의 담은 수량 합 — $rework = false 면 부적합품 재생산( 12-09 )을 뺀다 ( 남은 지시 수량 계산 )
    public function directedQty(bool $rework = true): float {
        if (!$this->sales_order_line_idx) {
            return 0;
        }
        return (float) WorkOrderSource::where('sales_order_line_idx', $this->sales_order_line_idx)
            ->whereHas('workOrder', fn ($q) => $q->where('status', '!=', 'CANCELED')->when(!$rework, fn ($w) => $w->whereNull('rework_action_idx')))
            ->sum('qty');
    }

    // 이 줄을 담은 작업지시( 취소 제외 ) 목록 — 수주 창 작업지시 칸 : 있으면 그 지시를 연다 ( 11-25 )
    public function directedWorkOrders(): array {
        if (!$this->sales_order_line_idx) {
            return [];
        }
        return WorkOrderSource::where('sales_order_line_idx', $this->sales_order_line_idx)
            ->whereHas('workOrder', fn ($q) => $q->where('status', '!=', 'CANCELED'))
            ->with('workOrder:work_order_idx,sheet_idx,wo_no,status')
            ->orderBy('work_order_idx')
            ->get()
            ->map(fn ($s) => [
                'work_order_idx' => (int) $s->work_order_idx,
                'sheet_idx'      => (int) $s->workOrder->sheet_idx,
                'wo_no'          => $s->workOrder->wo_no,
                'status'         => $s->workOrder->status,
                'qty'            => (float) $s->qty,
            ])->values()->all();
    }

    // 다른 표가 이 줄을 가리키는가 ( 취소된 작업지시 · 출하 · 발주 출처 포함 ) — 가리키면 지우지 않고 취소한다
    //   작업지시 출처 · 출하 줄은 restrictOnDelete 라 지우면 문구 없이 500 이 났고, 발주 출처는 cascade 라 연결이 조용히 사라졌다
    public function hasReference(): bool {
        $id = $this->sales_order_line_idx;
        if (!$id) {
            return false;
        }
        return WorkOrderSource::where('sales_order_line_idx', $id)->exists()
            || \MesCore\Shipment\Models\ShipmentLine::where('sales_order_line_idx', $id)->exists()
            || \Illuminate\Support\Facades\DB::table('production_plan_source')->where('sales_order_line_idx', $id)->exists()   // 생산계획도 restrictOnDelete ( 12-09 )
            || \Illuminate\Support\Facades\DB::table('purchase_order_line_source')->where('sales_order_line_idx', $id)->exists();
    }

    // 수량을 이 아래로 줄일 수 없다 ( 12-14 : 현물 전환 수량도 )
    public function minQty(): float {
        return max((float) $this->produced_qty, (float) $this->shipped_qty + (float) $this->repair_qty + $this->pendingShipQty());
    }

    // 출하로 끝난 수량 ( 12-14 ) = 출하 + 공정 중 현물 전환 — 이만큼이면 줄 완료 ( 전환분은 현물수정 수주로 따로 나간다 )
    public function closedQty(): float {
        return (float) $this->shipped_qty + (float) $this->repair_qty;
    }

    // 줄 상태를 출하 · 전환 수량에 맞춘다 ( 취소 줄은 그대로 ) — 바뀌었으면 true
    public function refreshShipStatus(): bool {
        if ($this->line_status === 'CANCELED') {
            return false;
        }
        $next = $this->closedQty() + 0.000001 >= (float) $this->qty ? 'DONE' : 'OPEN';
        if ($this->line_status === $next) {
            return false;
        }
        $this->line_status = $next;
        return true;
    }
}
