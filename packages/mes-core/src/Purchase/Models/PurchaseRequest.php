<?php

namespace MesCore\Purchase\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

// 구매요청 ( 11-30 ) — 공구 관리에서 요청 · 구매관리 「공구 요청」 탭에서 발주 · 상태는 PurchaseRequestService::refresh
class PurchaseRequest extends Model {
    use \MesCore\Support\SerializesLocalDate;   // 날짜 JSON = KST ( 12-02 · 기본은 UTC 로 바꿔 9 시간 어긋나 보였다 )

    protected $table      = 'purchase_request';
    protected $primaryKey = 'purchase_request_idx';

    const CREATED_AT = 'create_datetime';
    const UPDATED_AT = 'update_datetime';

    const STATUSES = [
        'REQUESTED' => '요청',
        'PARTIAL'   => '일부 발주',
        'ORDERED'   => '발주 완료',
        'RECEIVED'  => '입고 완료',
        'REJECTED'  => '반려',
        'CANCELED'  => '취소',
        'CLOSED'    => '완료 처리',
    ];
    // 발주할 수 있는 상태 ( 남은 수량이 있음 )
    const OPEN_STATUSES = ['REQUESTED', 'PARTIAL'];
    // 사람이 정한 상태 — 발주 · 입고로 다시 계산하지 않는다
    const FIXED_STATUSES = ['REJECTED', 'CANCELED', 'CLOSED'];

    protected $fillable = ['request_no', 'request_type', 'request_date', 'need_date', 'reason', 'status', 'reject_reason', 'handled_account_idx', 'handled_at', 'request_account_idx'];

    protected function casts(): array {
        return ['request_date' => 'date:Y-m-d', 'need_date' => 'date:Y-m-d', 'handled_at' => 'datetime'];
    }

    protected static function booted(): void {
        static::creating(fn (self $m) => $m->create_account_idx ??= Auth::id() ?? 0);
        static::updating(fn (self $m) => $m->update_account_idx = Auth::id());
    }

    public function lines() {
        return $this->hasMany(PurchaseRequestLine::class, 'purchase_request_idx', 'purchase_request_idx')->orderBy('line_no');
    }
}
