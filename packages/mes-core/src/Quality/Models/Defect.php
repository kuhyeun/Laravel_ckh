<?php

namespace MesCore\Quality\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

// 불량 — 입고 · 공정 · 출하 검사 불합격분 ( DefectService ). 유형 = DEFECT_TYPE · 검사 취소면 is_canceled = Y
class Defect extends Model {
    use \MesCore\Support\SerializesLocalDate;   // 날짜 JSON = KST ( 12-02 · 기본은 UTC 로 바꿔 9 시간 어긋나 보였다 )

    protected $table      = 'defect';
    protected $primaryKey = 'defect_idx';

    const CREATED_AT = 'create_datetime';
    const UPDATED_AT = null;

    protected $fillable = [
        'inspection_idx', 'insp_type', 'item_idx', 'lot_idx', 'partner_idx', 'work_order_op_idx', 'run_idx', 'equipment_idx', 'equipment_src', 'shipment_line_idx',
        'qty', 'defect_type_code', 'reason', 'occurred_at', 'is_canceled', 'create_account_idx',
    ];

    protected function casts(): array {
        return [
            'qty'         => 'decimal:6',
            'occurred_at' => 'datetime',
        ];
    }

    protected static function booted(): void {
        static::creating(function (self $m) {
            $m->create_account_idx ??= Auth::id() ?? 0;
            // 불량 설비 ( 12-01 · 설비별 불량분석 ) — 공정 불량만 · 검사에서 고른 설비가 있으면 그것( MANUAL ) · 없으면 실적 → 추정 ( DefectEquipment )
            if ($m->insp_type === 'PROCESS') {
                if ($m->equipment_idx) {
                    $m->equipment_src ??= 'MANUAL';
                } else {
                    [$m->equipment_idx, $m->equipment_src] = app(\MesCore\Quality\Services\DefectEquipment::class)
                        ->resolve($m->work_order_op_idx ? (int) $m->work_order_op_idx : null, $m->run_idx ? (int) $m->run_idx : null, $m->occurred_at);
                }
            }
        });
    }
}
