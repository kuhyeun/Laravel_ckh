<?php

namespace MesCore\Production\Models;

use Illuminate\Database\Eloquent\Model;
use MesCore\Config\Models\Item;
use MesCore\Stock\Models\Lot;
use MesCore\Support\RecordsAccount;

// 작업지시 품목 줄 ( PRD-03 ) — docs/screens/50-생산.md
//   지시서( WorkOrderSheet ) 한 장에 여러 줄. 품목 · 라우팅 · BOM 사본 · 공정 · 자재 · 생산 LOT 은 줄마다
//   저장 · LOT 발급 · 공정 / 자재 사본 · 취소는 WorkOrderService, 지시서 단위는 WorkOrderSheetService
class WorkOrder extends Model {
    use \MesCore\Support\SerializesLocalDate;   // 날짜 JSON = KST ( 12-02 · 기본은 UTC 로 바꿔 9 시간 어긋나 보였다 )
    use RecordsAccount;

    protected $table      = 'work_order';
    protected $primaryKey = 'work_order_idx';

    const CREATED_AT = 'create_datetime';
    const UPDATED_AT = 'update_datetime';

    const SOURCES = [
        'ORDER'  => '수주',
        'STOCK'  => '재고',
        'MANUAL' => '수동',
    ];

    const STATUSES = [
        'WAIT'     => '대기',
        'RUN'      => '진행',
        'DONE'     => '완료',
        'CANCELED' => '취소',
    ];

    protected $fillable = [
        'sheet_idx', 'line_no', 'wo_no', 'source', 'item_idx', 'routing_idx', 'bom_idx', 'lot_idx', 'lot_rule_idx', 'lot_mode',
        'target_qty', 'scan_qty', 'run_qty_mode', 'start_date', 'due_date', 'status', 'approval_status', 'remark', 'production_plan_idx',
        'parent_work_order_idx',   // 반제품 지시 → 그 반제품을 쓰는 완제품 지시 ( 수주 수량과 무관 )
    ];

    protected $attributes = [
        'status'          => 'WAIT',
        'approval_status' => 'NONE',
    ];

    protected function casts(): array {
        return [
            'target_qty' => 'decimal:6',
            'repair_qty' => 'decimal:6',   // 공정 중 현물 전환 수량 ( 12-14 )
            'scan_qty'   => 'decimal:6',
            'start_date' => 'date:Y-m-d',
            'due_date'   => 'date:Y-m-d',
        ];
    }

    public function sheet() {
        return $this->belongsTo(WorkOrderSheet::class, 'sheet_idx', 'sheet_idx');
    }

    public function item() {
        return $this->belongsTo(Item::class, 'item_idx', 'item_idx');
    }

    // 반제품 지시의 부모 ( 완제품 지시 ) · 완제품 지시의 반제품 지시들
    public function parent() {
        return $this->belongsTo(self::class, 'parent_work_order_idx', 'work_order_idx');
    }

    public function semiChildren() {
        return $this->hasMany(self::class, 'parent_work_order_idx', 'work_order_idx');
    }

    // 실적마다 LOT ( RUN 방식 — 지시 LOT 없음 · docs/실적LOT-설계.md )
    const LOT_MODE_WO  = 'WO';
    const LOT_MODE_RUN = 'RUN';

    public function isRunLot(): bool {
        return $this->lot_mode === self::LOT_MODE_RUN;
    }

    public function lot() {
        return $this->belongsTo(Lot::class, 'lot_idx', 'lot_idx');
    }

    public function ops() {
        return $this->hasMany(WorkOrderOp::class, 'work_order_idx', 'work_order_idx')->orderBy('seq');
    }

    // 주 자재 행만 ( 대체 자재 행은 각 행의 substitutes — 부족 · 진행 요약은 주 자재 기준 )
    public function materials() {
        return $this->hasMany(WorkOrderMaterial::class, 'work_order_idx', 'work_order_idx')->whereNull('substitute_of_idx')->orderBy('seq');
    }

    // 대체 자재 행까지 전부 ( 출고 · 보유 · 사용처리 · 반납 )
    public function allMaterials() {
        return $this->hasMany(WorkOrderMaterial::class, 'work_order_idx', 'work_order_idx')->orderBy('seq');
    }

    public function sources() {
        return $this->hasMany(WorkOrderSource::class, 'work_order_idx', 'work_order_idx');
    }

    // 만들 수량 ( 12-14 ) = 지시 수량 − 공정 중 현물 전환 수량 — 완료 판단 · 초과 경고 · 첫 공정 기준 · 남은 수량이 이것을 쓴다
    //   지시 수량( target_qty )은 원래 값 그대로 둔다 ( 몇 개를 지시했는지 기록 )
    public function planQty(): float {
        return max(0.0, (float) $this->target_qty - (float) $this->repair_qty);
    }

    // 대기( 실적 없음 )만 수량 · 공정 · 품목을 고칠 수 있다
    public function isEditable(): bool {
        return $this->status === 'WAIT';
    }

    // 출처 생산계획 ( 계획에서 만든 지시 — 수주에서 바로 만든 지시는 없음 )
    public function plan() {
        return $this->belongsTo(ProductionPlan::class, 'production_plan_idx', 'production_plan_idx');
    }
}
