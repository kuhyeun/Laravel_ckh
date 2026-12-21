<?php

namespace MesCore\Quality\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

// 부적합품 처리 ( 12-09 ) — 불량 하나를 여러 번에 나눠 처리할 수 있다 ( NonconformService )
class NonconformAction extends Model {
    use \MesCore\Support\SerializesLocalDate;

    protected $table      = 'nonconform_action';
    protected $primaryKey = 'action_idx';

    const CREATED_AT = 'create_datetime';
    const UPDATED_AT = null;

    const ACTIONS = ['SCRAP' => '폐기', 'REMAKE' => '새로 생산', 'REWORK' => '재작업', 'CLOSED' => '처리 완료( 기존 )'];

    // 작업지시를 만드는 처리 ( 재생산 — 그 지시를 취소하면 처리 대기로 )
    const REMAKES = ['REMAKE', 'REWORK'];

    protected $fillable = ['defect_idx', 'action', 'qty', 'production_plan_idx', 'work_order_idx', 'start_op_idx', 'remark', 'is_canceled', 'create_account_idx', 'canceled_by', 'canceled_at'];

    protected function casts(): array {
        return ['qty' => 'decimal:6', 'canceled_at' => 'datetime'];
    }

    protected static function booted(): void {
        static::creating(fn (self $m) => $m->create_account_idx ??= Auth::id() ?? 0);
    }
}
