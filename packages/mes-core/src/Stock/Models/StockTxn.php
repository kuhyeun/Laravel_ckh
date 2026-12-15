<?php

namespace MesCore\Stock\Models;

use Illuminate\Database\Eloquent\Model;
use MesCore\Config\Models\Partner;
use MesCore\Support\RecordsAccount;

// 수불 전표 머리 — 입고( IN_PURCHASE ) · 나중에 출고 · 이동 · 조정도 같은 표
//   status 는 줄에서 계산한다 ( refreshStatus )
class StockTxn extends Model {
    use \MesCore\Support\SerializesLocalDate;   // 날짜 JSON = KST ( 12-02 · 기본은 UTC 로 바꿔 9 시간 어긋나 보였다 )
    use RecordsAccount;

    protected $table      = 'stock_txn';
    protected $primaryKey = 'stock_txn_idx';

    const CREATED_AT = 'create_datetime';
    const UPDATED_AT = 'update_datetime';

    const TYPES = [
        'IN_PURCHASE' => '구매 입고',
        'MOVE'        => '창고이동',
        'ADJUST'      => '재고조정',
        'LOT_CHANGE'  => 'LOT 전환',   // 재고조정의 다른 품목 새 LOT · LOT 분리 · 합치기 ( 11-25 )
        'CUT'         => '절단',       // 절단관리 — 원 LOT 을 잘라 결과 LOT 들로 ( 12-02 )
        'ISSUE_WO'      => '자재출고',
        'IN_RETURN'     => '자재반납',
        'IN_LEFTOVER'   => '잔재 입고',   // 쓰고 남은 토막을 다른 품목으로 ( 11-12 )
        'IN_PRODUCTION' => '생산 입고',
        'OUT_SHIPMENT'  => '출하',
        'OUT_MISC'      => '기타출고',
        'OUT_SUBCON'    => '외주 출고',   // 품목 외주로 보낸 자재 ( 11-26 · SubconItemService )
        'IN_SUBCON'     => '외주 입고',   // 품목 외주에서 받은 새 LOT ( 11-26 )
        'IN_REPAIR'     => '현물 입고',   // 현물수정 — 제품 재고를 현물품으로 바꾸거나 돌아온 출하품을 현물품으로 받음 ( 12-09 · RepairStockService )
        'SCRAP_INSP'    => '검사 불량 폐기',   // 출하검사 불합격 수량을 재고에서 뺌 ( 12-03 · inspection_idx · 검사 취소하면 되돌림 )
    ];

    const STATUSES = [
        'WAIT'     => '검사대기',
        'DONE'     => '완료',
        'CANCELED' => '취소',
    ];

    protected $fillable = ['txn_no', 'txn_type', 'occurred_at', 'recorded_at', 'partner_idx', 'status', 'remark',
        'subcon_order_line_idx', 'subcon_issue_idx',
        'inspection_idx',
        'repair_work_order_idx',
        'repair_run_idx'];   // 현물 자동 출고를 만든 실적 ( 12-15 )   // 현물 입고 · 공정 중 전환으로 멈춘 작업지시 ( 12-09 )   // 검사 불량 폐기의 검사 ( 12-03 )   // 외주 건으로 보낸 자재 출고 ( 11-23 · 출고관리 [외주] )

    protected function casts(): array {
        return [
            'occurred_at' => 'datetime',
            'recorded_at' => 'datetime',
        ];
    }

    public function lines() {
        return $this->hasMany(StockTxnLine::class, 'stock_txn_idx', 'stock_txn_idx')->orderBy('line_no');
    }

    public function partner() {
        return $this->belongsTo(Partner::class, 'partner_idx', 'partner_idx');
    }

    // 현물 입고 · 공정 중 전환의 작업지시 ( 12-09 · RepairStockService )
    public function repairWorkOrder() {
        return $this->belongsTo(\MesCore\Production\Models\WorkOrder::class, 'repair_work_order_idx', 'work_order_idx');
    }

    // 등록한 사람 ( 12-02 · 절단관리 목록 「작업자」 )
    public function creator() {
        return $this->belongsTo(\MesCore\Auth\Models\User::class, 'create_account_idx', 'account_idx');
    }

    // 줄 상태로 머리 상태를 맞춘다 — 검사대기 줄이 있으면 WAIT, 모두 취소면 CANCELED, 그 외 DONE
    public function refreshStatus(): void {
        $statuses = $this->lines()->pluck('line_status');
        $this->status = $statuses->contains('WAIT') ? 'WAIT'
            : ($statuses->isNotEmpty() && $statuses->every(fn ($s) => $s === 'CANCELED') ? 'CANCELED' : 'DONE');
        $this->save();
    }
}
